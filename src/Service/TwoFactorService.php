<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\TwoFactor;
use Escalated\Symfony\Entity\TwoFactorAttempts;
use Escalated\Symfony\Security\AccessFeatures;
use Escalated\Symfony\Security\SecretSealer;
use Escalated\Symfony\Security\UserKeyResolver;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * TOTP (RFC 6238: SHA-1, 6 digits, 30 s steps) through pragmarx/google2fa,
 * single-use recovery codes, and the enrolment records
 * (ADR 2026-10-29-configurable-access-features, "Two-factor").
 *
 * Secrets and recovery codes are sealed at rest with {@see SecretSealer}.
 */
class TwoFactorService
{
    /** Steps of clock drift accepted either side of now. */
    public const WINDOW = 1;

    /** The runtime setting that wins over `escalated.two_factor.required` once saved. */
    public const REQUIRED_SETTING = 'two_factor_required';

    /** The answer when another request changed the enrolment between the read and the lock. */
    public const CHANGED = 'Two-factor authentication was changed at the same moment. Try again.';

    /** Attempts to enter a code per window, over the challenge and turning it off. */
    private const ATTEMPTS = 5;
    private const ATTEMPT_WINDOW = 60;

    private const SECRET_CONTEXT = 'escalated-two-factor-secret';
    private const RECOVERY_CONTEXT = 'escalated-two-factor-recovery-codes';

    private readonly Google2FA $google2fa;
    private readonly bool $required;

    /** Number of the last savepoint. */
    private int $savepoints = 0;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecretSealer $sealer,
        private readonly AccessFeatures $features = new AccessFeatures(),
        private readonly ?SettingsService $settings = null,
        mixed $required = false,
        private readonly string $issuer = 'Escalated',
    ) {
        $this->google2fa = new Google2FA();
        $this->google2fa->setWindow(self::WINDOW);
        $this->required = \is_bool($required) ? $required : (\is_scalar($required) && (filter_var($required, \FILTER_VALIDATE_BOOL, \FILTER_NULL_ON_FAILURE) ?? false));
    }

    /** A random 32-character base32 secret (160 bits). */
    public function generateSecret(): string
    {
        return $this->google2fa->generateSecretKey(32);
    }

    /** The otpauth:// URI an authenticator app reads from a QR code. */
    public function qrUri(string $secret, string $account): string
    {
        return $this->google2fa->getQRCodeUrl('' !== $this->issuer ? $this->issuer : 'Escalated', $account, $secret);
    }

    /** Eight random single-use recovery codes. */
    public function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < 8; ++$i) {
            $codes[] = strtoupper(bin2hex(random_bytes(4))).'-'.strtoupper(bin2hex(random_bytes(4)));
        }

        return $codes;
    }

    /**
     * Start (or restart) a pending enrolment for the user: an earlier pending
     * one is replaced. A confirmed enrolment is left alone; disable it first.
     * A user has one row, so of two setups at the same moment one is refused.
     * Nothing is flushed. An enrolment read before does not match the new
     * setup: read it again.
     *
     * @return array{secret: string, recovery_codes: list<string>}
     *
     * @throws \DomainException when the user has a confirmed enrolment, or when
     *                          another request changed the setup meanwhile
     */
    public function begin(int|string $userId): array
    {
        $twoFactor = $this->enrolmentFor($userId);
        if (true === $twoFactor?->isConfirmed()) {
            throw new \DomainException('Two-factor authentication is already enabled.');
        }

        $secret = $this->generateSecret();
        $codes = $this->generateRecoveryCodes();
        $setup = (new TwoFactor())
            ->setUserId($userId)
            ->setMethod('totp')
            ->setSealedSecret($this->sealer->seal($secret, self::SECRET_CONTEXT))
            ->setSealedRecoveryCodes($this->sealRecoveryCodes($codes));

        try {
            $stored = $this->transactional(function () use ($twoFactor, $setup): bool {
                if (null !== $twoFactor) {
                    $current = $this->locked($twoFactor->getId());
                    if (null === $current || !self::isAsRead($twoFactor, $current)) {
                        return false;
                    }
                    // A new row, so that nothing read or changed before can reach the new setup.
                    $this->delete($twoFactor);
                }
                $this->insert($setup);

                return true;
            });
        } catch (UniqueConstraintViolationException $e) {
            throw new \DomainException('Another two-factor setup was started at the same moment.', 0, $e);
        }
        if (!$stored) {
            throw new \DomainException('The two-factor setup was changed at the same moment.');
        }
        if (null !== $twoFactor) {
            $this->forget($twoFactor);
        }

        return ['secret' => $secret, 'recovery_codes' => $codes];
    }

    /**
     * Store a new row without the entity manager, which a failed flush closes.
     */
    private function insert(TwoFactor $twoFactor): void
    {
        $metadata = $this->em->getClassMetadata(TwoFactor::class);
        $values = $types = [];
        foreach ($metadata->getFieldNames() as $field) {
            $value = $metadata->getFieldValue($twoFactor, $field);
            if ($metadata->isIdentifier($field)) {
                if ($metadata->idGenerator->isPostInsertGenerator()) {
                    continue;
                }
                $value = $metadata->idGenerator->generateId($this->em, $twoFactor);
            }
            $column = $metadata->getColumnName($field);
            $values[$column] = $value;
            $types[$column] = $metadata->getTypeOfField($field);
        }

        if (1 !== (int) $this->em->getConnection()->insert($this->table(TwoFactor::class), $values, $types)) {
            throw new \RuntimeException('The two-factor setup was not stored.');
        }
    }

    /**
     * All or nothing. In a transaction of the host a savepoint, whatever DBAL
     * does with nested ones, so that an error leaves that transaction usable.
     *
     * @template T
     *
     * @param callable(): T $do
     *
     * @return T
     *
     * @throws ServiceUnavailableHttpException when the database refuses it because of a simultaneous
     *                                         change, as PostgreSQL does from REPEATABLE READ on
     */
    private function transactional(callable $do): mixed
    {
        $connection = $this->em->getConnection();
        // MySQL has one savepoint per name.
        $savepoint = $connection->isTransactionActive() ? 'escalated_two_factor_'.++$this->savepoints : null;
        try {
            null === $savepoint ? $connection->beginTransaction() : $connection->createSavepoint($savepoint);
        } catch (\Throwable $e) {
            throw self::tryAgain($e);
        }

        $committing = false;
        try {
            $result = $do();
            if (null !== $savepoint) {
                if ($connection->isRollbackOnly()) {
                    // A success would be reported for a change that is never stored.
                    throw new ServiceUnavailableHttpException(1, 'The open database transaction can only be rolled back.');
                }
                $connection->releaseSavepoint($savepoint);

                return $result;
            }
            $committing = true;
            // Not Connection::transactional(): that of DBAL 3 ignores a commit that returns false.
            if (false === $connection->commit()) {
                throw new \RuntimeException('The transaction was not committed.');
            }

            return $result;
        } catch (\Throwable $e) {
            try {
                null === $savepoint ? self::rollBack($connection) : $connection->rollbackSavepoint($savepoint);
            } catch (\Throwable) {
                // A deadlock on MySQL has ended the transaction, and the savepoint with it. DBAL does
                // not notice, so the host must not take a commit for a success.
                if (null !== $savepoint && $connection->isTransactionActive()) {
                    $connection->setRollbackOnly();
                }
            }

            // SQLite refuses a commit while another connection is reading.
            throw $committing && $connection->getDatabasePlatform() instanceof SQLitePlatform ? new ServiceUnavailableHttpException(1, self::CHANGED, $e) : self::tryAgain($e);
        }
    }

    private static function rollBack(Connection $connection): void
    {
        try {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        } catch (\Throwable) {
            // It had ended, or is ended below.
        }
        if (!$connection->getDatabasePlatform() instanceof SQLitePlatform) {
            return;
        }

        // SQLite keeps a transaction open that it could not commit, and DBAL takes it for ended.
        $native = $connection->getNativeConnection();
        if (!$native instanceof \PDO) {
            // Fails when it had ended.
            $connection->executeStatement('ROLLBACK');
        } elseif ($native->inTransaction()) {
            // PDO keeps count of it too.
            $native->rollBack();
        }
    }

    /** The answer when another request was in the way, else the error itself. */
    private static function tryAgain(\Throwable $e): \Throwable
    {
        // DBAL does not know the lock timeout of PostgreSQL as retryable.
        return $e instanceof RetryableException || ($e instanceof DriverException && '55P03' === $e->getSQLState())
            ? new ServiceUnavailableHttpException(1, self::CHANGED, $e)
            : $e;
    }

    /**
     * The table as mapped by the host: with its prefix and schema.
     *
     * @param class-string $entity
     */
    private function table(string $entity): string
    {
        return $this->em->getConfiguration()->getQuoteStrategy()->getTableName($this->em->getClassMetadata($entity), $this->em->getConnection()->getDatabasePlatform());
    }

    /** Enable a pending enrolment; false when it was removed, replaced or confirmed since it was read. */
    public function confirm(TwoFactor $twoFactor): bool
    {
        return $this->useLocked($twoFactor, static fn (array $current): ?array => $current['isEnabled']
            ? null
            : ['isEnabled' => true, 'verifiedAt' => new \DateTimeImmutable()]);
    }

    /** Remove every enrolment the user has (confirmed or pending); the number removed. */
    public function remove(int|string $userId): int
    {
        $rows = $this->em->getRepository(TwoFactor::class)->findBy(['userId' => $userId]);
        foreach ($rows as $row) {
            $this->em->remove($row);
        }
        $this->em->flush();

        return \count($rows);
    }

    /**
     * Remove the enrolment as it was read, at the user's own request. A
     * confirmed one is first handed to `$check`; when that returns errors, or
     * another request changed or replaced the enrolment since it was read,
     * nothing is removed.
     *
     * One transaction, so a code is not used up when the removal fails. The
     * row is locked, so no other request changes it until it is deleted.
     * Nothing is flushed, so other pending changes stay pending.
     *
     * @param callable(TwoFactor): (array<string, string>|null) $check
     *
     * @return array<string, string>|null the errors
     */
    public function removeChecked(TwoFactor $twoFactor, callable $check): ?array
    {
        $unitOfWork = $this->em->getUnitOfWork();
        $before = array_map(static fn (TwoFactor $entity): array => [$entity, clone $entity, $unitOfWork->getOriginalEntityData($entity)], $this->entitiesOf($twoFactor));
        $refused = null;
        try {
            $errors = $this->transactional(function () use ($twoFactor, $check, &$refused): ?array {
                $current = $this->locked($twoFactor->getId());
                if (null === $current && null === $this->enrolmentFor($twoFactor->getUserId())) {
                    return null;
                }
                // Not the enrolment the user meant: a new setup has another ID or secret.
                if (null === $current || !self::isAsRead($twoFactor, $current)) {
                    return ['code' => self::CHANGED];
                }
                $refused = $current['isEnabled'] ? $check($twoFactor) : null;
                if (null !== $refused) {
                    // Rolled back, with what `$check` may have stored.
                    throw new \RuntimeException('The removal was refused.');
                }

                $this->delete($twoFactor);

                return null;
            });
        } catch (\Throwable $e) {
            // A code that `$check` accepted is not used up after all. What the host changed stays pending.
            $metadata = $this->em->getClassMetadata(TwoFactor::class);
            foreach ($before as [$entity, $was, $saved]) {
                foreach (['lastUsedStep', 'sealedRecoveryCodes', 'updatedAt'] as $field) {
                    $this->setField($entity, $field, $metadata->getFieldValue($was, $field), $saved[$field] ?? null);
                }
            }

            return $refused ?? throw $e;
        }
        if (null === $errors) {
            $this->forget($twoFactor);
        }

        return $errors;
    }

    /**
     * The entity manager must not give back or save the deleted enrolment. Only
     * once it is deleted: after an error the host's own changes stay pending.
     */
    private function forget(TwoFactor $twoFactor): void
    {
        // The managed one may be another object.
        $managed = $this->em->getUnitOfWork()->tryGetById($twoFactor->getId(), TwoFactor::class);
        if ($managed instanceof TwoFactor) {
            $this->em->detach($managed);
        }
    }

    /** Delete the row, which must be locked and as read. */
    private function delete(TwoFactor $twoFactor): void
    {
        $deleted = $this->em->createQueryBuilder()
            ->delete(TwoFactor::class, 't')
            ->where('t.id = :id')
            ->andWhere('t.isEnabled = :enabled')
            ->setParameter('id', $twoFactor->getId())
            ->setParameter('enabled', $twoFactor->isConfirmed(), Types::BOOLEAN)
            ->getQuery()
            ->execute();
        if (1 !== $deleted) {
            throw new \RuntimeException('The two-factor enrolment could not be deleted: it has changed.');
        }
    }

    /**
     * Count an attempt to enter a code of this confirmed enrolment: null, or
     * the seconds to wait when there are none left. When the host's connection
     * does not commit it at once, on a connection of its own, so that a
     * rollback does not undo the count.
     *
     * @throws ServiceUnavailableHttpException when it cannot be counted
     */
    public function countAttempt(TwoFactor $confirmed): ?int
    {
        $connection = $this->em->getConnection();
        $own = null;
        try {
            if (self::commitsAtOnce($connection)) {
                return $this->count($connection, (string) $confirmed->getUserId(), $this->table(TwoFactorAttempts::class));
            }
            if ($connection->getDatabasePlatform() instanceof SQLitePlatform) {
                // It has one writer: either the count or the open transaction would fail.
                throw new \LogicException('SQLite cannot write next to an open transaction.');
            }
            $own = self::another($connection);

            return $this->count($own, (string) $confirmed->getUserId(), $this->qualifiedTable($connection));
        } catch (\Throwable $e) {
            throw new ServiceUnavailableHttpException($e instanceof RetryableException ? 1 : self::ATTEMPT_WINDOW, 'The two-factor attempt could not be counted, so no code was checked.', $e);
        } finally {
            $own?->close();
        }
    }

    private static function commitsAtOnce(Connection $connection): bool
    {
        // Without auto-commit DBAL opens a transaction as soon as it connects.
        if ($connection->isTransactionActive() || !$connection->isAutoCommit()) {
            return false;
        }
        if (!$connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            return true;
        }
        if ($connection instanceof PrimaryReadReplicaConnection) {
            $connection->ensureConnectedToPrimary();
        }

        // The driver options may turn it off, which DBAL does not see. Nor can it begin a
        // transaction after a read then, so no flush works, and no code is checked after the count.
        return 1 === (int) $connection->fetchOne('SELECT @@autocommit');
    }

    /** A new connection to the same database, which commits each statement. */
    private static function another(Connection $connection): Connection
    {
        $params = $connection->getParams();
        // A persistent one could be the connection that has the transaction open.
        unset($params['persistent'], $params['primary']['persistent']);
        if (\extension_loaded('pdo')) {
            unset($params['driverOptions'][\PDO::ATTR_PERSISTENT], $params['primary']['driverOptions'][\PDO::ATTR_PERSISTENT]);
        }
        $another = DriverManager::getConnection($params, $connection->getConfiguration());
        $another->setAutoCommit(true);
        // The host may have changed the database since it connected, for example per tenant.
        $platform = $connection->getDatabasePlatform();
        if ($platform instanceof AbstractMySQLPlatform) {
            $another->executeStatement('SET autocommit = 1');
            $another->executeStatement('USE '.$platform->quoteSingleIdentifier((string) $connection->fetchOne('SELECT DATABASE()')));
        }

        return $another;
    }

    /**
     * The table of the attempts as the host's connection finds it. On
     * PostgreSQL with its schema, which the host may have changed since it
     * connected. Not set on the new connection: a pooler such as PgBouncer may
     * run each statement in another session.
     */
    private function qualifiedTable(Connection $connection): string
    {
        $table = $this->table(TwoFactorAttempts::class);
        if (!$connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            return $table;
        }
        $qualified = $connection->fetchOne("SELECT quote_ident(n.nspname) || '.' || quote_ident(c.relname) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = to_regclass(?)", [$table]);

        return \is_string($qualified) ? $qualified : throw new \RuntimeException('The table of the attempts was not found.');
    }

    /** Each step is one conditional write, so simultaneous requests cannot share an attempt. */
    private function count(Connection $connection, string $userKey, string $table): ?int
    {
        // Hashed, as the collation of the table may not tell `a` from `A`.
        $userKey = hash('sha256', $userKey);
        // Again when another request stored the first attempt or began a new window in between.
        for ($try = 0; $try < 3; ++$try) {
            $now = time();
            $connection->executeStatement("UPDATE {$table} SET attempts = 0, reset_at = ? WHERE user_key = ? AND reset_at <= ?", [$now + self::ATTEMPT_WINDOW, $userKey, $now]);
            if (1 === (int) $connection->executeStatement("UPDATE {$table} SET attempts = attempts + 1 WHERE user_key = ? AND attempts < ? AND reset_at > ?", [$userKey, self::ATTEMPTS, $now])) {
                return null;
            }

            $stored = $connection->fetchAssociative("SELECT attempts, reset_at FROM {$table} WHERE user_key = ?", [$userKey]);
            if (false === $stored) {
                try {
                    if (1 === (int) $connection->executeStatement("INSERT INTO {$table} (user_key, attempts, reset_at) VALUES (?, 1, ?)", [$userKey, $now + self::ATTEMPT_WINDOW])) {
                        return null;
                    }
                } catch (UniqueConstraintViolationException) {
                }
                continue;
            }
            $wait = (int) $stored['reset_at'] - time();
            if ((int) $stored['attempts'] >= self::ATTEMPTS && $wait > 0) {
                return $wait;
            }
        }

        // For example, a trigger can skip a row without an error.
        throw new \RuntimeException('The attempt was not stored.');
    }

    /**
     * The user's enrolment, confirmed or pending; one at most. The collation of
     * the column may take `AgentA` for `agenta`: an unfinished setup, which can
     * be replaced and removed without a code, must be of exactly this user.
     */
    public function enrolmentFor(int|string $userId): ?TwoFactor
    {
        $twoFactor = $this->find(['userId' => $userId]);

        return true === $twoFactor?->isConfirmed() || (string) $twoFactor?->getUserId() === (string) UserKeyResolver::normalize($userId) ? $twoFactor : null;
    }

    /**
     * The fields of the row as it is now, held until the transaction ends;
     * null when it is gone. An array, so an entity the host has changed is not
     * overwritten. SQLite has no row locks, and there a transaction that reads
     * first fails instead of waiting, so there a write to no row comes first,
     * which triggers of the host do not see.
     *
     * @return array<string, mixed>|null
     */
    private function locked(?int $id): ?array
    {
        if ($this->em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->em->createQueryBuilder()
                ->update(TwoFactor::class, 't')
                ->set('t.userId', 't.userId')
                ->where('1 = 0')
                ->getQuery()
                ->execute();
        }

        return $this->em->createQueryBuilder()
            ->select('t')
            ->from(TwoFactor::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getArrayResult()[0] ?? null;
    }

    /**
     * Whether the locked row is still the setup that was read, in the same state.
     *
     * @param array<string, mixed> $current
     */
    private static function isAsRead(TwoFactor $twoFactor, array $current): bool
    {
        return $current['isEnabled'] === $twoFactor->isConfirmed()
            && $current['sealedSecret'] === $twoFactor->getSealedSecret()
            && (string) $current['userId'] === (string) $twoFactor->getUserId();
    }

    /**
     * Store the fields `$use` returns for the enrolment as it is now, under
     * the lock; false when that is null, or when the enrolment was removed,
     * confirmed or replaced since it was read. So of two requests with the
     * same code one succeeds, and two with different codes both do. Nothing is
     * flushed, and only the stored fields change in the entity, so other
     * pending changes stay pending.
     *
     * @param callable(array<string, mixed>): (array<string, mixed>|null) $use
     */
    private function useLocked(TwoFactor $twoFactor, callable $use): bool
    {
        $new = $this->transactional(function () use ($twoFactor, $use): ?array {
            $current = $this->locked($twoFactor->getId());
            $new = null !== $current && self::isAsRead($twoFactor, $current) ? $use($current) : null;
            if (null === $new) {
                return null;
            }

            $new['updatedAt'] = new \DateTimeImmutable();
            $update = $this->em->createQueryBuilder()
                ->update(TwoFactor::class, 't')
                ->where('t.id = :id')
                ->setParameter('id', $twoFactor->getId());
            foreach ($new as $field => $value) {
                $update->set('t.'.$field, ':'.$field)->setParameter($field, $value);
            }

            return 1 === $update->getQuery()->execute() ? $new : null;
        });
        if (null === $new) {
            return false;
        }

        $this->setStored($twoFactor, $new);

        return true;
    }

    /**
     * Put stored values in the entity, as saved ones: a later flush must not write them again.
     *
     * @param array<string, mixed> $values
     */
    private function setStored(TwoFactor $twoFactor, array $values): void
    {
        foreach ($this->entitiesOf($twoFactor) as $entity) {
            foreach ($values as $field => $value) {
                $this->setField($entity, $field, $value, $value);
            }
        }
    }

    private function setField(TwoFactor $entity, string $field, mixed $value, mixed $saved): void
    {
        $this->em->getClassMetadata(TwoFactor::class)->setFieldValue($entity, $field, $value);
        if ($this->em->contains($entity)) {
            $this->em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($entity), $field, $saved);
        }
    }

    /**
     * The enrolment, and the one the entity manager has of it when find() gave a copy.
     *
     * @return list<TwoFactor>
     */
    private function entitiesOf(TwoFactor $twoFactor): array
    {
        $managed = $this->em->getUnitOfWork()->tryGetById($twoFactor->getId(), TwoFactor::class);

        return $managed instanceof TwoFactor && $managed !== $twoFactor ? [$twoFactor, $managed] : [$twoFactor];
    }

    public function confirmedFor(int|string|null $userId): ?TwoFactor
    {
        if (null === $userId) {
            return null;
        }

        return $this->find(['userId' => $userId, 'isEnabled' => true]);
    }

    /**
     * The row as it is stored. The entity manager gives back an entity it has
     * read before, although another request may have changed the row since, or
     * the host may have changed it without saving. That one stays as it is, and
     * the answer is a copy with the stored values.
     *
     * @param array<string, mixed> $criteria
     */
    private function find(array $criteria): ?TwoFactor
    {
        $known = $this->em->getUnitOfWork()->getIdentityMap()[TwoFactor::class] ?? [];
        $repository = $this->em->getRepository(TwoFactor::class);
        $twoFactor = $repository->findOneBy($criteria);
        if (null === $twoFactor || !\in_array($twoFactor, $known, true)) {
            return $twoFactor;
        }

        // By the same criteria, not the ID: a new setup may have replaced it since.
        $metadata = $this->em->getClassMetadata(TwoFactor::class);
        $query = $this->em->createQueryBuilder()->select('t')->from(TwoFactor::class, 't');
        foreach ($criteria as $field => $value) {
            $query->andWhere("t.{$field} = :{$field}")->setParameter($field, $value, $metadata->getTypeOfField($field));
        }
        $stored = $query->getQuery()->getArrayResult()[0] ?? null;
        if (null === $stored) {
            return null;
        }
        $copy = clone $twoFactor;
        // DBAL 3 reads the step, a BIGINT, as a string.
        $step = null === $stored['lastUsedStep'] ? null : (int) $stored['lastUsedStep'];
        $same = self::isAsRead($twoFactor, $stored)
            && $twoFactor->getLastUsedStep() === $step
            && $twoFactor->getSealedRecoveryCodes() === $stored['sealedRecoveryCodes'];
        foreach ($stored as $field => $value) {
            $metadata->setFieldValue($copy, $field, $value);
        }

        return $same ? $twoFactor : $copy;
    }

    public function pendingFor(int|string|null $userId): ?TwoFactor
    {
        if (null === $userId) {
            return null;
        }

        $twoFactor = $this->enrolmentFor($userId);

        return true === $twoFactor?->isConfirmed() ? null : $twoFactor;
    }

    /** Whether the code is valid for the secret right now (no replay check). */
    public function verify(string $secret, string $code): bool
    {
        $code = self::normalizeCode($code);

        return 1 === preg_match('/^\d{6}$/', $code) && true === $this->google2fa->verifyKey($secret, $code, self::WINDOW);
    }

    /**
     * Verify a code for an enrolment and record its time step, refusing a
     * step at or before the last one accepted (so a code works once).
     */
    public function verifyAndConsume(TwoFactor $twoFactor, string $code): bool
    {
        $code = self::normalizeCode($code);
        if (1 !== preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $secret = $this->secretOf($twoFactor);
        if (null === $secret) {
            return false;
        }

        return $this->useLocked($twoFactor, function (array $current) use ($secret, $code): ?array {
            // 0, not null: with null the library returns true instead of the step.
            $step = $this->google2fa->verifyKeyNewer($secret, $code, (int) $current['lastUsedStep'], self::WINDOW);

            return \is_int($step) ? ['lastUsedStep' => $step] : null;
        });
    }

    /** Use a recovery code: true, and the code is removed, when it matches one. */
    public function useRecoveryCode(TwoFactor $twoFactor, string $code): bool
    {
        $code = strtoupper(trim($code));
        if ('' === $code) {
            return false;
        }

        return $this->useLocked($twoFactor, function (array $current) use ($code): ?array {
            $codes = $this->openRecoveryCodes($current['sealedRecoveryCodes']);
            foreach ($codes as $index => $candidate) {
                if (hash_equals(strtoupper($candidate), $code)) {
                    unset($codes[$index]);

                    return ['sealedRecoveryCodes' => $this->sealRecoveryCodes(array_values($codes))];
                }
            }

            return null;
        });
    }

    public function secretOf(TwoFactor $twoFactor): ?string
    {
        return $this->sealer->open($twoFactor->getSealedSecret(), self::SECRET_CONTEXT);
    }

    /**
     * @return list<string>
     */
    public function recoveryCodesOf(TwoFactor $twoFactor): array
    {
        return $this->openRecoveryCodes($twoFactor->getSealedRecoveryCodes());
    }

    /**
     * @return list<string>
     */
    private function openRecoveryCodes(?string $sealed): array
    {
        $json = $this->sealer->open($sealed, self::RECOVERY_CONTEXT);
        if (null === $json) {
            return [];
        }
        $codes = json_decode($json, true);

        return \is_array($codes) ? array_values(array_filter($codes, 'is_string')) : [];
    }

    /**
     * Whether staff must enrol: the `two_factor_required` setting once an
     * admin has saved it, else `escalated.two_factor.required`. Only while the
     * two-factor switch is on.
     */
    public function required(): bool
    {
        if (!$this->features->twoFactor()) {
            return false;
        }

        try {
            return $this->settings?->getBool(self::REQUIRED_SETTING, $this->required) ?? $this->required;
        } catch (\Throwable) {
            // The settings table may not exist yet.
            return $this->required;
        }
    }

    /**
     * @param list<string> $codes
     */
    private function sealRecoveryCodes(array $codes): string
    {
        return $this->sealer->seal(json_encode($codes, \JSON_THROW_ON_ERROR), self::RECOVERY_CONTEXT);
    }

    private static function normalizeCode(string $code): string
    {
        return preg_replace('/\s+/', '', $code) ?? '';
    }
}
