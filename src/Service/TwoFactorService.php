<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Escalated\Symfony\Doctrine\UserIdType;
use Escalated\Symfony\Entity\TwoFactor;
use Escalated\Symfony\Security\AccessFeatures;
use Escalated\Symfony\Security\SecretSealer;
use PragmaRX\Google2FA\Google2FA;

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

    /** Attempts to enter a code per window, over the challenge and turning it off. */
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
     * Start (or restart) a pending enrolment for the user: any earlier pending
     * one is replaced. A confirmed enrolment is left alone, also when it was
     * confirmed at this moment; disable it first. Of two setups at the same
     * moment the newest counts. Nothing is locked before the insert: on MySQL,
     * first setups that do so stop each other.
     *
     * @return array{secret: string, recovery_codes: list<string>}
     *
     * @throws \DomainException when the user has a confirmed enrolment, or when
     *                          another setup has already replaced this one
     */
    public function begin(int|string $userId): array
    {
        $secret = $this->generateSecret();
        $codes = $this->generateRecoveryCodes();

        $twoFactor = (new TwoFactor())->setUserId($userId)->setMethod('totp');
        $this->storeSecret($twoFactor, $secret);
        $this->storeRecoveryCodes($twoFactor, $codes);
        try {
            $this->em->getConnection()->transactional(function () use ($userId, $twoFactor): void {
                $this->em->persist($twoFactor);
                $this->em->flush();
                $this->em->detach($twoFactor);

                foreach ($this->em->getRepository(TwoFactor::class)->findBy(['userId' => $userId, 'isEnabled' => false], ['id' => 'ASC']) as $pending) {
                    if ($pending->getId() < $twoFactor->getId()) {
                        $this->em->detach($pending);
                        $this->deleteAsRead($pending);
                    }
                }
            });
        } catch (\Throwable $e) {
            // As after a failed flush: what it wrote was rolled back.
            $this->em->close();

            throw $e;
        }

        // An earlier setup confirmed until now stays; this one could not be.
        if (null !== $this->confirmedFor($userId)) {
            $this->deleteAsRead($twoFactor);

            throw new \DomainException('Two-factor authentication is already enabled.');
        }
        if ($this->pendingFor($userId)?->getId() !== $twoFactor->getId()) {
            throw new \DomainException('Another two-factor setup was started at the same moment.');
        }

        return ['secret' => $secret, 'recovery_codes' => $codes];
    }

    /**
     * Enable a pending enrolment; false when it is gone or no longer pending,
     * when another one of the user is confirmed, or when a newer setup exists.
     * Two setups at the same moment can both be pending, so all of the user's
     * rows are held, and the checks read again after that.
     */
    public function confirm(TwoFactor $twoFactor): bool
    {
        $userId = $twoFactor->getUserId();
        $ids = $this->idsOf($userId);

        return $this->em->getConnection()->transactional(function () use ($twoFactor, $userId, $ids): bool {
            array_map($this->locked(...), $ids);

            return null === $this->confirmedFor($userId)
                && $this->pendingFor($userId)?->getId() === $twoFactor->getId()
                && $this->useLocked($twoFactor, static fn (): array => ['isEnabled' => true, 'verifiedAt' => new \DateTimeImmutable()]);
        });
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
     * Remove the user's enrolments at their own request. A confirmed one is
     * first handed to `$check`; when that returns errors nothing is removed.
     *
     * One transaction, so a code is not used up when the removal fails. The
     * rows are read again under a lock, so no other request changes them until
     * they are deleted; a row that is not as it was read stops the removal.
     * Nothing is flushed, so other pending changes stay pending.
     *
     * @param callable(TwoFactor): (array<string, string>|null) $check
     *
     * @return array<string, string>|null the errors of `$check`
     */
    public function removeChecked(int|string $userId, callable $check): ?array
    {
        $ids = $this->idsOf($userId);
        if ([] === $ids) {
            return null;
        }

        return $this->em->getConnection()->transactional(function () use ($ids, $check): ?array {
            $rows = array_values(array_filter(array_map($this->locked(...), $ids)));
            $confirmed = array_values(array_filter($rows, static fn (TwoFactor $row): bool => $row->isConfirmed()));
            $errors = [] !== $confirmed ? $check($confirmed[0]) : null;
            if (null !== $errors) {
                return $errors;
            }

            // Before the deletes: after a rollback they are read anew.
            array_walk($rows, fn (TwoFactor $row) => $this->em->detach($row));
            foreach ($rows as $row) {
                if (!$this->deleteAsRead($row)) {
                    throw new \RuntimeException('Two-factor authentication could not be disabled: the enrolment has changed.');
                }
            }

            return null;
        });
    }

    /**
     * Count an attempt to enter a code of this confirmed enrolment: null, or
     * the seconds to wait when there are none left. Each step is one
     * conditional write, so simultaneous requests cannot share an attempt. Not
     * part of the removal's transaction, so one that fails keeps the count.
     */
    public function countAttempt(TwoFactor $confirmed): ?int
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
        if (1 === $counted) {
            return null;
        }

        $resetAt = $this->em->createQueryBuilder()
            ->select('t.attemptsResetAt')
            ->from(TwoFactor::class, 't')
            ->where('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getSingleColumnResult();

        return max(1, (int) ($resetAt[0] ?? 0) - $now);
    }

    /**
     * The IDs of the user's rows, by a plain read. It comes before the
     * transaction: on SQLite one that reads before it writes fails instead of
     * waiting for its turn, and on MySQL it would fix an older snapshot.
     *
     * @return list<int>
     */
    private function idsOf(int|string $userId): array
    {
        return array_map('intval', $this->em->createQueryBuilder()
            ->select('t.id')
            ->from(TwoFactor::class, 't')
            ->where('t.userId = :userId')
            ->setParameter('userId', $userId, UserIdType::NAME)
            ->orderBy('t.id', 'ASC')
            ->getQuery()
            ->getSingleColumnResult());
    }

    /**
     * The row as it is now, held until the transaction ends, whatever this
     * request has loaded before; null when it is gone. SQLite has no row
     * locks, so a write that changes nothing comes first. By ID: on MySQL a
     * search by user also locks the gap, which stops first setups of others.
     */
    private function locked(?int $id): ?TwoFactor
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
            ->setHint(Query::HINT_REFRESH, true)
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getResult()[0] ?? null;
    }

    /**
     * Store the fields `$use` returns for the enrolment as it is now, under
     * the lock; false when that is null, or when the enrolment is gone or was
     * confirmed since it was read. So of two requests with the same code one
     * succeeds, and two with different codes both do. Nothing is flushed, so
     * other pending changes stay pending.
     *
     * @param callable(TwoFactor): (array<string, mixed>|null) $use
     */
    private function useLocked(TwoFactor $twoFactor, callable $use): bool
    {
        $confirmed = $twoFactor->isConfirmed();

        return $this->em->getConnection()->transactional(function () use ($twoFactor, $confirmed, $use): bool {
            $current = $this->locked($twoFactor->getId());
            $new = $current?->isConfirmed() === $confirmed ? $use($current) : null;
            if (null === $new) {
                return false;
            }

            $update = $this->em->createQueryBuilder()
                ->update(TwoFactor::class, 't')
                ->where('t.id = :id')
                ->setParameter('id', $current->getId());
            foreach ($new + ['updatedAt' => new \DateTimeImmutable()] as $field => $value) {
                $update->set('t.'.$field, ':'.$field)->setParameter($field, $value);
            }
            if (1 !== $update->getQuery()->execute()) {
                $this->em->detach($current);

                return false;
            }
            $this->em->refresh($current);

            return true;
        });
    }

    private function deleteAsRead(TwoFactor $row): bool
    {
        return 1 === $this->em->createQueryBuilder()
            ->delete(TwoFactor::class, 't')
            ->where('t.id = :id')
            ->andWhere('t.isEnabled = :enabled')
            ->setParameter('id', $row->getId())
            ->setParameter('enabled', $row->isConfirmed(), Types::BOOLEAN)
            ->getQuery()
            ->execute();
    }

    public function confirmedFor(int|string|null $userId): ?TwoFactor
    {
        if (null === $userId) {
            return null;
        }

        return $this->em->getRepository(TwoFactor::class)->findOneBy(['userId' => $userId, 'isEnabled' => true], ['id' => 'ASC']);
    }

    public function pendingFor(int|string|null $userId): ?TwoFactor
    {
        if (null === $userId) {
            return null;
        }

        return $this->em->getRepository(TwoFactor::class)->findOneBy(['userId' => $userId, 'isEnabled' => false], ['id' => 'DESC']);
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

        return $this->useLocked($twoFactor, function (TwoFactor $current) use ($code): ?array {
            $secret = $this->secretOf($current);
            if (null === $secret) {
                return null;
            }

            // 0, not null: with null the library returns true instead of the step.
            $step = $this->google2fa->verifyKeyNewer($secret, $code, $current->getLastUsedStep() ?? 0, self::WINDOW);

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

        return $this->useLocked($twoFactor, function (TwoFactor $current) use ($code): ?array {
            $codes = $this->recoveryCodesOf($current);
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
        $json = $this->sealer->open($twoFactor->getSealedRecoveryCodes(), self::RECOVERY_CONTEXT);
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

    private function storeSecret(TwoFactor $twoFactor, string $secret): void
    {
        $twoFactor->setSealedSecret($this->sealer->seal($secret, self::SECRET_CONTEXT));
    }

    /**
     * @param list<string> $codes
     */
    private function storeRecoveryCodes(TwoFactor $twoFactor, array $codes): void
    {
        $twoFactor->setSealedRecoveryCodes($this->sealRecoveryCodes($codes));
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
