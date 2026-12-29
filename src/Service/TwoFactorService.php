<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\TwoFactor;
use Escalated\Symfony\Security\AccessFeatures;
use Escalated\Symfony\Security\SecretSealer;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactory;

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

    /** Attempts to enter a code per window, over the challenge and turning it off; the limiter has the same. */
    private const ATTEMPTS = 5;
    private const ATTEMPT_WINDOW = 60;

    private const SECRET_CONTEXT = 'escalated-two-factor-secret';
    private const RECOVERY_CONTEXT = 'escalated-two-factor-recovery-codes';

    private readonly Google2FA $google2fa;
    private readonly bool $required;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SecretSealer $sealer,
        private readonly AccessFeatures $features = new AccessFeatures(),
        private readonly ?SettingsService $settings = null,
        mixed $required = false,
        private readonly string $issuer = 'Escalated',
        private readonly ?RateLimiterFactory $limiter = null,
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
        $sealedSecret = $this->sealer->seal($secret, self::SECRET_CONTEXT);
        $sealedCodes = $this->sealRecoveryCodes($codes);
        if (null !== $twoFactor) {
            // The row keeps its ID: an entity that took over the new secret could confirm it.
            $this->em->detach($twoFactor);
            if (!$this->useLocked(clone $twoFactor, static fn (): array => ['sealedSecret' => $sealedSecret, 'sealedRecoveryCodes' => $sealedCodes, 'lastUsedStep' => null])) {
                throw new \DomainException('The two-factor setup was changed at the same moment.');
            }

            return ['secret' => $secret, 'recovery_codes' => $codes];
        }

        try {
            $this->insert((new TwoFactor())->setUserId($userId)->setMethod('totp')->setSealedSecret($sealedSecret)->setSealedRecoveryCodes($sealedCodes));
        } catch (UniqueConstraintViolationException $e) {
            throw new \DomainException('Another two-factor setup was started at the same moment.', 0, $e);
        }

        return ['secret' => $secret, 'recovery_codes' => $codes];
    }

    /**
     * Store a new row without the entity manager, which a failed flush closes.
     * In a transaction of the host it has a savepoint: on PostgreSQL a refused
     * row would end that transaction.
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

        $connection = $this->em->getConnection();
        if (!$connection->isTransactionActive()) {
            $connection->insert($metadata->getTableName(), $values, $types);

            return;
        }
        $connection->createSavepoint('escalated_two_factor');
        try {
            $connection->insert($metadata->getTableName(), $values, $types);
        } catch (UniqueConstraintViolationException $e) {
            $connection->rollbackSavepoint('escalated_two_factor');

            throw $e;
        }
        $connection->releaseSavepoint('escalated_two_factor');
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
        return $this->em->getConnection()->transactional(function () use ($twoFactor, $check): ?array {
            $id = $twoFactor->getId();
            $current = $this->locked($id);
            if (null === $current && null === $this->enrolmentFor($twoFactor->getUserId())) {
                return null;
            }
            // Not the enrolment the user meant: a new setup has another ID or secret.
            if (null === $current || !self::isAsRead($twoFactor, $current)) {
                return ['code' => self::CHANGED];
            }
            $errors = $current['isEnabled'] ? $check($twoFactor) : null;
            if (null !== $errors) {
                return $errors;
            }

            // Before the delete: after a rollback it is read anew.
            $this->em->detach($twoFactor);
            $deleted = $this->em->createQueryBuilder()
                ->delete(TwoFactor::class, 't')
                ->where('t.id = :id')
                ->andWhere('t.isEnabled = :enabled')
                ->setParameter('id', $id)
                ->setParameter('enabled', $current['isEnabled'], Types::BOOLEAN)
                ->getQuery()
                ->execute();
            if (1 !== $deleted) {
                throw new \RuntimeException('Two-factor authentication could not be disabled: the enrolment has changed.');
            }

            return null;
        });
    }

    /**
     * Count an attempt to enter a code of this confirmed enrolment: null, or
     * the seconds to wait when there are none left. Each step is one
     * conditional write, so simultaneous requests cannot share an attempt. Not
     * part of the removal's transaction, so one that fails keeps the count.
     *
     * Counted in the row and in the cache pool, which keeps the count when the
     * host rolls its transaction back; either one refuses. The transaction
     * holds the row until both are written, so the pool misses no attempt.
     *
     * @throws ServiceUnavailableHttpException when the host has a transaction
     *                                         open and the pool stores nothing
     */
    public function countAttempt(TwoFactor $confirmed): ?int
    {
        $connection = $this->em->getConnection();

        return $connection->isTransactionActive()
            ? $this->count($confirmed, true)
            : $connection->transactional(fn (): ?int => $this->count($confirmed, false));
    }

    private function count(TwoFactor $confirmed, bool $mayRollBack): ?int
    {
        $id = $confirmed->getId();
        $now = time();
        $this->em->createQueryBuilder()
            ->update(TwoFactor::class, 't')
            ->set('t.attempts', '0')
            ->set('t.attemptsResetAt', ':resetAt')
            ->where('t.id = :id')
            ->andWhere('t.attemptsResetAt <= :now')
            ->setParameter('resetAt', $now + self::ATTEMPT_WINDOW)
            ->setParameter('id', $id)
            ->setParameter('now', $now)
            ->getQuery()
            ->execute();
        $counted = $this->em->createQueryBuilder()
            ->update(TwoFactor::class, 't')
            ->set('t.attempts', 't.attempts + 1')
            ->where('t.id = :id')
            ->andWhere('t.attempts < :limit')
            ->setParameter('id', $id)
            ->setParameter('limit', self::ATTEMPTS)
            ->getQuery()
            ->execute();
        $row = $this->em->createQueryBuilder()
            ->select('t.attempts', 't.attemptsResetAt')
            ->from(TwoFactor::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getArrayResult()[0] ?? null;
        if (1 !== $counted) {
            return max(1, (int) ($row['attemptsResetAt'] ?? 0) - $now);
        }

        $wait = $this->countInCache($confirmed, $mayRollBack, (int) ($row['attempts'] ?? 0), $now);
        if (null !== $wait) {
            // No code is checked, so it must not count towards the row's window either.
            $this->em->createQueryBuilder()
                ->update(TwoFactor::class, 't')
                ->set('t.attempts', 't.attempts - 1')
                ->where('t.id = :id')
                ->setParameter('id', $id)
                ->getQuery()
                ->execute();
        }

        return $wait;
    }

    /** A pool that does not store the attempt is only accepted while the row keeps the count. */
    private function countInCache(TwoFactor $confirmed, bool $mayRollBack, int $inRow, int $now): ?int
    {
        // For a pool in this database: a failed statement must not end the transaction.
        $connection = $this->em->getConnection();
        $connection->createSavepoint('escalated_two_factor');
        $limit = $error = null;
        try {
            // The secret, as another database behind the same pool can have the same ID.
            $limiter = $this->limiter?->create('enrolment-'.hash('sha256', (string) $confirmed->getSealedSecret()));
            $limit = $limiter?->consume();
            // Attempts the row has and the pool missed, for example while it was down.
            $missed = true === $limit?->isAccepted() && $mayRollBack ? $inRow - self::ATTEMPTS + $limit->getRemainingTokens() : 0;
            if ($missed > 0) {
                $limit = $limiter->consume($missed);
            }
            // A cache pool does not report a failed write, but then has the attempt left.
            if (true === $limit?->isAccepted() && $limiter->consume(0)->getRemainingTokens() > $limit->getRemainingTokens()) {
                $limit = null;
            }
        } catch (\Throwable $error) {
            $limit = null;
        }
        if (null === $limit) {
            $connection->rollbackSavepoint('escalated_two_factor');
            if ($mayRollBack) {
                throw new ServiceUnavailableHttpException(self::ATTEMPT_WINDOW, 'The two-factor attempt could not be counted: the pool escalated.guest_rate_limit.cache_pool did not store it.', $error);
            }

            return null;
        }
        $connection->releaseSavepoint('escalated_two_factor');

        return $limit->isAccepted() ? null : min(self::ATTEMPT_WINDOW, max(1, $limit->getRetryAfter()->getTimestamp() - $now));
    }

    /** The user's enrolment, confirmed or pending; one at most. */
    public function enrolmentFor(int|string $userId): ?TwoFactor
    {
        return $this->em->getRepository(TwoFactor::class)->findOneBy(['userId' => $userId]);
    }

    /**
     * The fields of the row as it is now, held until the transaction ends;
     * null when it is gone. An array, so an entity the host has changed is not
     * overwritten. SQLite has no row locks, and there a transaction that reads
     * first fails instead of waiting, so a write that changes nothing comes
     * first.
     *
     * @return array<string, mixed>|null
     */
    private function locked(?int $id): ?array
    {
        $this->em->createQueryBuilder()
            ->update(TwoFactor::class, 't')
            ->set('t.userId', 't.userId')
            ->where('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->execute();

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
        return $current['isEnabled'] === $twoFactor->isConfirmed() && $current['sealedSecret'] === $twoFactor->getSealedSecret();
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
        return $this->em->getConnection()->transactional(function () use ($twoFactor, $use): bool {
            $current = $this->locked($twoFactor->getId());
            if (null === $current || !self::isAsRead($twoFactor, $current)) {
                return false;
            }
            $new = $use($current);
            if (null === $new) {
                return false;
            }

            $new['updatedAt'] = new \DateTimeImmutable();
            $update = $this->em->createQueryBuilder()
                ->update(TwoFactor::class, 't')
                ->where('t.id = :id')
                ->setParameter('id', $twoFactor->getId());
            foreach ($new as $field => $value) {
                $update->set('t.'.$field, ':'.$field)->setParameter($field, $value);
            }
            if (1 !== $update->getQuery()->execute()) {
                return false;
            }

            // In the entity too, as saved values: a later flush must not write them again.
            $managed = $this->em->contains($twoFactor);
            foreach ($new as $field => $value) {
                $this->em->getClassMetadata(TwoFactor::class)->setFieldValue($twoFactor, $field, $value);
                if ($managed) {
                    $this->em->getUnitOfWork()->setOriginalEntityProperty(spl_object_id($twoFactor), $field, $value);
                }
            }

            return true;
        });
    }

    public function confirmedFor(int|string|null $userId): ?TwoFactor
    {
        if (null === $userId) {
            return null;
        }

        return $this->em->getRepository(TwoFactor::class)->findOneBy(['userId' => $userId, 'isEnabled' => true]);
    }

    public function pendingFor(int|string|null $userId): ?TwoFactor
    {
        if (null === $userId) {
            return null;
        }

        return $this->em->getRepository(TwoFactor::class)->findOneBy(['userId' => $userId, 'isEnabled' => false]);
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
