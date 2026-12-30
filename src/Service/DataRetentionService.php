<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Escalated\Symfony\Entity\Attachment;
use Escalated\Symfony\Entity\AuditLog;
use Escalated\Symfony\Entity\CustomFieldValue;
use Escalated\Symfony\Entity\DelayedAction;
use Escalated\Symfony\Entity\GuestVerification;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketFollower;

/**
 * The data retention settings (Admin/Settings/DataRetention) and the purge
 * they drive, as escalated-laravel's DataRetentionController and
 * `escalated:purge-expired` command.
 *
 * Every setting defaults to "never", and "never" purges nothing.
 */
class DataRetentionService
{
    public const TICKET_CHOICES = ['never', '1_year', '2_years', '3_years', '5_years'];
    public const ATTACHMENT_CHOICES = self::TICKET_CHOICES;
    public const AUDIT_LOG_CHOICES = ['never', '90_days', '180_days', '365_days'];

    /** Soft-deleted tickets are removed for good after this many days. */
    public const GRACE_DAYS = 30;

    private const DAYS = [
        'never' => null,
        '90_days' => 90,
        '180_days' => 180,
        '365_days' => 365,
        '1_year' => 365,
        '2_years' => 730,
        '3_years' => 1095,
        '5_years' => 1825,
    ];

    /** @var list<int> the attachments whose files could not be deleted in this purge */
    private array $failedAttachments = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SettingsService $settings,
        private readonly ?AttachmentRemover $attachments = null,
    ) {
    }

    /**
     * @return array{retention_closed_tickets: string, retention_attachments: string, retention_audit_logs: string, retention_user_data_gdpr: bool}
     */
    public function settings(): array
    {
        return [
            'retention_closed_tickets' => $this->settings->get('retention_closed_tickets', 'never') ?? 'never',
            'retention_attachments' => $this->settings->get('retention_attachments', 'never') ?? 'never',
            'retention_audit_logs' => $this->settings->get('retention_audit_logs', 'never') ?? 'never',
            'retention_user_data_gdpr' => $this->settings->getBool('retention_user_data_gdpr', false),
        ];
    }

    public static function days(?string $choice): ?int
    {
        return self::DAYS[$choice ?? 'never'] ?? null;
    }

    /**
     * What a purge would remove now. Zeros rather than an error when the
     * tables are not there yet.
     *
     * @return array{tickets: int, attachments: int, audit_logs: int}
     */
    public function preview(): array
    {
        $preview = ['tickets' => 0, 'attachments' => 0, 'audit_logs' => 0];

        try {
            if (null !== $cutoff = $this->cutoff('retention_closed_tickets')) {
                $preview['tickets'] = $this->count($this->closedTickets($cutoff));
            }
            if (null !== $cutoff = $this->cutoff('retention_attachments')) {
                $preview['attachments'] = $this->count($this->olderThan(Attachment::class, $cutoff));
            }
            if (null !== $cutoff = $this->cutoff('retention_audit_logs')) {
                $preview['audit_logs'] = $this->count($this->olderThan(AuditLog::class, $cutoff));
            }
        } catch (\Throwable) {
            return ['tickets' => 0, 'attachments' => 0, 'audit_logs' => 0];
        }

        return $preview;
    }

    /**
     * Apply the retention settings. Closed tickets past their cutoff are
     * soft-deleted (or deleted for good with $force); attachments and audit
     * log rows past theirs are deleted; tickets soft-deleted more than
     * {@see GRACE_DAYS} days ago are deleted for good; expired guest
     * verification codes are deleted. With $dryRun nothing changes and the
     * counts say what would have.
     *
     * Attachment files go with their rows. `files_left` counts the files no
     * storage here can delete, `files_failed` those that could not be deleted
     * now: these keep their attachment and ticket until the next purge.
     *
     * Each count is null when its setting is "never".
     *
     * @return array{tickets: ?int, attachments: ?int, audit_logs: ?int, grace_expired: int, guest_verifications: int, files_left: int, files_failed: int}
     */
    public function purge(bool $dryRun = false, bool $force = false, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $this->failedAttachments = [];
        $result = ['tickets' => null, 'attachments' => null, 'audit_logs' => null, 'grace_expired' => 0, 'guest_verifications' => 0, 'files_left' => 0, 'files_failed' => 0];

        if (null !== $cutoff = $this->cutoff('retention_closed_tickets', $now)) {
            $ids = $this->ids($this->closedTickets($cutoff));
            $result['tickets'] = \count($ids);
            if (!$dryRun && [] !== $ids) {
                if ($force) {
                    $result['tickets'] = $this->hardDeleteTickets($ids, $result);
                } else {
                    $this->em->createQueryBuilder()
                        ->update(Ticket::class, 't')
                        ->set('t.deletedAt', ':now')
                        ->where('t.id IN (:ids)')
                        ->setParameter('now', $now)
                        ->setParameter('ids', $ids)
                        ->getQuery()
                        ->execute();
                }
            }
        }

        if (null !== $cutoff = $this->cutoff('retention_attachments', $now)) {
            $expired = $this->olderThan(Attachment::class, $cutoff);
            $result['attachments'] = $this->count($expired);
            if (!$dryRun && $result['attachments'] > 0) {
                $batch = $expired->select('r.id')->andWhere('r.id > :last')->orderBy('r.id')->setMaxResults(500);
                $last = 0;
                while ([] !== $ids = array_map('intval', $batch->setParameter('last', $last)->getQuery()->getSingleColumnResult())) {
                    $result['attachments'] -= \count($this->removeAttachments($ids, $result));
                    $last = max($ids);
                }
            }
        }

        if (null !== $cutoff = $this->cutoff('retention_audit_logs', $now)) {
            $result['audit_logs'] = $this->count($this->olderThan(AuditLog::class, $cutoff));
            if (!$dryRun && $result['audit_logs'] > 0) {
                $this->em->createQueryBuilder()
                    ->delete(AuditLog::class, 'r')
                    ->where('r.createdAt < :cutoff')
                    ->setParameter('cutoff', $cutoff)
                    ->getQuery()
                    ->execute();
            }
        }

        $graceIds = $this->ids($this->em->createQueryBuilder()
            ->from(Ticket::class, 't')
            ->where('t.deletedAt IS NOT NULL')
            ->andWhere('t.deletedAt < :grace')
            ->setParameter('grace', $now->modify('-'.self::GRACE_DAYS.' days')));
        $result['grace_expired'] = \count($graceIds);
        if (!$dryRun && [] !== $graceIds) {
            $result['grace_expired'] = $this->hardDeleteTickets($graceIds, $result);
        }

        $expired = $this->em->createQueryBuilder()
            ->from(GuestVerification::class, 'g')
            ->where('g.expiresAt <= :now')
            ->setParameter('now', $now);
        $result['guest_verifications'] = (int) (clone $expired)->select('COUNT(g.id)')->getQuery()->getSingleScalarResult();
        if (!$dryRun && $result['guest_verifications'] > 0) {
            $this->em->createQueryBuilder()
                ->delete(GuestVerification::class, 'g')
                ->where('g.expiresAt <= :now')
                ->setParameter('now', $now)
                ->getQuery()
                ->execute();
        }

        return $result;
    }

    private function cutoff(string $setting, ?\DateTimeImmutable $now = null): ?\DateTimeImmutable
    {
        $days = self::days($this->settings->get($setting, 'never'));

        return null === $days ? null : ($now ?? new \DateTimeImmutable())->modify('-'.$days.' days');
    }

    private function closedTickets(\DateTimeImmutable $cutoff): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->from(Ticket::class, 't')
            ->where('t.status = :closed')
            ->andWhere('t.closedAt < :cutoff')
            ->andWhere('t.deletedAt IS NULL')
            ->setParameter('closed', Ticket::STATUS_CLOSED)
            ->setParameter('cutoff', $cutoff);
    }

    /**
     * @param class-string $class
     */
    private function olderThan(string $class, \DateTimeImmutable $cutoff): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->from($class, 'r')
            ->where('r.createdAt < :cutoff')
            ->setParameter('cutoff', $cutoff);
    }

    private function count(QueryBuilder $qb): int
    {
        $alias = $qb->getRootAliases()[0];

        return (int) (clone $qb)->select(sprintf('COUNT(%s.id)', $alias))->getQuery()->getSingleScalarResult();
    }

    /**
     * @return list<int>
     */
    private function ids(QueryBuilder $qb): array
    {
        return array_map('intval', (clone $qb)->select('t.id')->getQuery()->getSingleColumnResult());
    }

    /**
     * Delete attachments with their files.
     *
     * @param list<int>           $ids
     * @param array<string, ?int> &$result
     *
     * @return list<int> the ones that stay because their file could not be deleted
     */
    private function removeAttachments(array $ids, array &$result): array
    {
        $remover = $this->attachments ?? new AttachmentRemover($this->em);
        // One that failed earlier in this purge is not tried again.
        foreach ($remover->remove(array_values(array_diff($ids, $this->failedAttachments))) as $id => $outcome) {
            if (AttachmentRemover::FAILED === $outcome) {
                $this->failedAttachments[] = $id;
                ++$result['files_failed'];
            } elseif (AttachmentRemover::FILE_LEFT === $outcome) {
                ++$result['files_left'];
            }
        }

        return array_values(array_intersect($ids, $this->failedAttachments));
    }

    /**
     * Delete the attachments of tickets and of their replies. An attachment of
     * a reply goes with the reply's ticket: merges used to move only the reply,
     * so the attachment can still name the ticket the reply came from.
     *
     * @param list<int>           $ids
     * @param array<string, ?int> &$result
     *
     * @return list<int> the tickets whose attachments are all gone
     */
    private function removeAttachmentsOf(array $ids, array &$result): array
    {
        $rows = $this->em->createQueryBuilder()
            ->select('a.id AS id', 'IDENTITY(a.ticket) AS ticket', 'IDENTITY(r.ticket) AS replyTicket')
            ->from(Attachment::class, 'a')
            ->leftJoin('a.reply', 'r')
            ->where('a.ticket IN (:ids)')
            ->orWhere('r.ticket IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getArrayResult();
        $owners = $moved = [];
        foreach ($rows as $row) {
            $owner = (int) ($row['replyTicket'] ?? $row['ticket']);
            if (\in_array($owner, $ids, true)) {
                $owners[(int) $row['id']] = $owner;
            }
            if (null !== $row['ticket'] && $owner !== (int) $row['ticket']) {
                $moved[$owner][] = (int) $row['id'];
            }
        }
        // Deleting the old ticket would take these rows along, also when the
        // reply's ticket stays because a file could not be deleted.
        foreach ($moved as $owner => $attachments) {
            $this->em->createQueryBuilder()
                ->update(Attachment::class, 'a')
                ->set('a.ticket', ':owner')
                ->where('a.id IN (:attachments)')
                ->setParameter('owner', $owner)
                ->setParameter('attachments', $attachments)
                ->getQuery()
                ->execute();
        }

        $keep = [];
        foreach ($this->removeAttachments(array_keys($owners), $result) as $failed) {
            $keep[] = $owners[$failed];
        }

        return array_values(array_diff($ids, $keep));
    }

    /**
     * Delete tickets for good. Replies, attachments, activities and subject
     * links go with them through the ORM; chat sessions, ratings, links, side
     * conversations, tags and workflow logs through their cascading foreign
     * keys; followers, custom field values and delayed actions, which hold the
     * ticket id without a foreign key, are deleted here. So are attachments,
     * first, because their files go with them; a ticket with a file that could
     * not be deleted waits for the next purge.
     *
     * @param list<int>           $ids
     * @param array<string, ?int> &$result
     *
     * @return int how many were deleted
     */
    private function hardDeleteTickets(array $ids, array &$result): int
    {
        $deleted = 0;
        foreach (array_chunk($ids, 100) as $chunk) {
            $deleted += $this->em->getConnection()->transactional(function () use ($chunk, &$result): int {
                // Held until the tickets are gone: a merge takes the same lock,
                // so no reply moves away while its files are being deleted.
                $this->em->createQueryBuilder()
                    ->select('t.id')
                    ->from(Ticket::class, 't')
                    ->where('t.id IN (:ids)')
                    ->orderBy('t.id')
                    ->setParameter('ids', $chunk)
                    ->getQuery()
                    ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                    ->getSingleColumnResult();

                return $this->hardDeleteLockedTickets($chunk, $result);
            });
        }

        return $deleted;
    }

    /**
     * @param list<int>           $ids
     * @param array<string, ?int> &$result
     */
    private function hardDeleteLockedTickets(array $ids, array &$result): int
    {
        $ids = $this->removeAttachmentsOf($ids, $result);
        if ([] === $ids) {
            return 0;
        }
        $this->em->createQueryBuilder()->delete(TicketFollower::class, 'f')->where('f.ticketId IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
        $this->em->createQueryBuilder()->delete(DelayedAction::class, 'd')->where('d.ticketId IN (:ids)')->setParameter('ids', $ids)->getQuery()->execute();
        $this->em->createQueryBuilder()->delete(CustomFieldValue::class, 'v')->where('v.entityType = :type')->andWhere('v.entityId IN (:ids)')->setParameter('type', 'ticket')->setParameter('ids', $ids)->getQuery()->execute();

        // Fresh copies, so the cascades see every reply and attachment
        // rather than whatever a managed instance happened to hold.
        $this->em->clear();
        foreach ($this->em->getRepository(Ticket::class)->findBy(['id' => $ids]) as $ticket) {
            $this->em->remove($ticket);
        }
        $this->em->flush();
        $this->em->clear();

        return \count($ids);
    }
}
