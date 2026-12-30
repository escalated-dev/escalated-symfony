<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Command;

use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\QueryBuilder;
use Escalated\Symfony\Entity\Attachment;
use Escalated\Symfony\Entity\AuditLog;
use Escalated\Symfony\Entity\GuestVerification;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketFollower;
use Escalated\Symfony\Mail\Inbound\LocalFileAttachmentStorage;
use Escalated\Symfony\Service\AttachmentRemover;
use Escalated\Symfony\Service\DataRetentionService;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Tests\Kernel\EscalatedKernelTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * `escalated:purge-expired`, escalated-laravel's PurgeExpiredDataCommand:
 * applies the retention settings saved on Admin/Settings/DataRetention.
 */
final class PurgeExpiredDataCommandTest extends EscalatedKernelTestCase
{
    private ApplicationTester $console;

    protected function setUp(): void
    {
        self::bootKernel();
        self::createSchema();

        $application = new Application(self::$kernel);
        $application->setAutoExit(false);
        $this->console = new ApplicationTester($application);
    }

    public function testNeverLeavesEverythingAlone(): void
    {
        $old = $this->ticket(Ticket::STATUS_CLOSED, new \DateTimeImmutable('-10 years'));
        $this->attachment($old, '-10 years');
        $this->auditLog('-10 years');

        $this->purge([]);

        self::assertSame(1, $this->rows(Ticket::class, 'deletedAt IS NULL'));
        self::assertSame(1, $this->rows(Attachment::class));
        self::assertSame(1, $this->rows(AuditLog::class));
        self::assertStringContainsString('Closed tickets: retention set to never', $this->console->getDisplay());
    }

    public function testOldClosedTicketsAreSoftDeletedAndRecentOrOpenOnesKept(): void
    {
        $this->set('retention_closed_tickets', '1_year');
        $old = $this->ticket(Ticket::STATUS_CLOSED, new \DateTimeImmutable('-400 days'));
        $recent = $this->ticket(Ticket::STATUS_CLOSED, new \DateTimeImmutable('-300 days'));
        $open = $this->ticket(Ticket::STATUS_OPEN, null);
        $resolved = $this->ticket(Ticket::STATUS_RESOLVED, new \DateTimeImmutable('-400 days'));

        $this->purge([]);

        $em = self::entityManager();
        $em->clear();
        self::assertNotNull($em->find(Ticket::class, $old->getId())?->getDeletedAt());
        foreach ([$recent, $open, $resolved] as $kept) {
            self::assertNull($em->find(Ticket::class, $kept->getId())?->getDeletedAt());
        }
        self::assertStringContainsString('Closed tickets: 1', $this->console->getDisplay());
    }

    public function testForceDeletesClosedTicketsForGoodWithTheirRows(): void
    {
        $this->set('retention_closed_tickets', '2_years');
        $old = $this->ticket(Ticket::STATUS_CLOSED, new \DateTimeImmutable('-800 days'));
        $kept = $this->ticket(Ticket::STATUS_CLOSED, new \DateTimeImmutable('-700 days'));
        $em = self::entityManager();
        $reply = (new Reply())->setTicket($old)->setBody('Thanks');
        $em->persist($reply);
        $em->persist((new TicketFollower())->setTicketId((int) $old->getId())->setUserId(7));
        $em->flush();
        $oldId = $old->getId();

        $this->purge(['--force' => true]);

        $em->clear();
        self::assertNull($em->find(Ticket::class, $oldId));
        self::assertNotNull($em->find(Ticket::class, $kept->getId()));
        self::assertSame(0, $this->rows(Reply::class));
        self::assertSame(0, $this->rows(TicketFollower::class));
    }

    public function testDryRunDeletesNothing(): void
    {
        $this->set('retention_closed_tickets', '1_year');
        $this->set('retention_attachments', '1_year');
        $this->set('retention_audit_logs', '90_days');
        $old = $this->ticket(Ticket::STATUS_CLOSED, new \DateTimeImmutable('-400 days'));
        $this->attachment($old, '-400 days');
        $this->auditLog('-100 days');
        $gone = $this->ticket(Ticket::STATUS_CLOSED, new \DateTimeImmutable('-10 days'));
        $gone->setDeletedAt(new \DateTimeImmutable('-31 days'));
        self::entityManager()->flush();

        $this->purge(['--dry-run' => true]);

        self::assertSame(2, $this->rows(Ticket::class));
        self::assertSame(1, $this->rows(Ticket::class, 'deletedAt IS NULL'));
        self::assertSame(1, $this->rows(Attachment::class));
        self::assertSame(1, $this->rows(AuditLog::class));
        $display = $this->console->getDisplay();
        self::assertStringContainsString('DRY RUN', $display);
        self::assertStringContainsString('Closed tickets: 1', $display);
        self::assertStringContainsString('Attachments: 1', $display);
        self::assertStringContainsString('Audit logs: 1', $display);
        self::assertStringContainsString('grace period: 1', $display);
    }

    public function testAttachmentsAndAuditLogsPastTheirCutoffAreDeleted(): void
    {
        $this->set('retention_attachments', '1_year');
        $this->set('retention_audit_logs', '90_days');
        $ticket = $this->ticket(Ticket::STATUS_OPEN, null);
        $this->attachment($ticket, '-400 days');
        $this->attachment($ticket, '-100 days');
        $this->auditLog('-100 days');
        $this->auditLog('-10 days');

        $this->purge([]);

        self::assertSame(1, $this->rows(Attachment::class));
        self::assertSame(1, $this->rows(AuditLog::class));
        self::assertSame(1, $this->rows(Ticket::class));
    }

    public function testSoftDeletedTicketsPastTheGracePeriodAndExpiredGuestCodesAreRemoved(): void
    {
        $expired = $this->ticket(Ticket::STATUS_OPEN, null);
        $expired->setDeletedAt(new \DateTimeImmutable('-31 days'));
        $grace = $this->ticket(Ticket::STATUS_OPEN, null);
        $grace->setDeletedAt(new \DateTimeImmutable('-5 days'));
        $em = self::entityManager();
        $em->persist(new GuestVerification('00000000-0000-0000-0000-000000000001', str_repeat('a', 64), 'lookup', str_repeat('b', 64), new \DateTimeImmutable('-1 minute')));
        $em->persist(new GuestVerification('00000000-0000-0000-0000-000000000002', str_repeat('a', 64), 'lookup', str_repeat('c', 64), new \DateTimeImmutable('+10 minutes')));
        $em->flush();
        $expiredId = $expired->getId();

        $this->purge([]);

        $em->clear();
        self::assertNull($em->find(Ticket::class, $expiredId));
        self::assertNotNull($em->find(Ticket::class, $grace->getId()));
        self::assertSame(1, $this->rows(GuestVerification::class));
        self::assertNotNull($em->find(GuestVerification::class, '00000000-0000-0000-0000-000000000002'));
    }

    public function testAPurgeDeletesAttachmentFilesUnlessAnotherAttachmentUsesThem(): void
    {
        $root = sys_get_temp_dir().'/escalated-purge-'.bin2hex(random_bytes(6));
        $storage = new LocalFileAttachmentStorage($root);
        $files = array_map(static fn (string $name): string => $storage->put($name, 'x', 'text/plain'), ['ticket.txt', 'reply.txt', 'shared.txt', 'old.txt']);
        [$ofTicket, $ofReply, $shared, $old] = $files;
        // A path the bundle did not write is not its to delete.
        file_put_contents($foreign = $root.'/foreign.txt', 'x');

        try {
            $this->set('retention_attachments', '1_year');
            $em = self::entityManager();
            $gone = $this->ticket(Ticket::STATUS_OPEN, null);
            $gone->setDeletedAt(new \DateTimeImmutable('-31 days'));
            $reply = (new Reply())->setTicket($gone)->setBody('Thanks');
            $em->persist($reply);
            $kept = $this->ticket(Ticket::STATUS_OPEN, null);
            $this->attachment($gone, '-1 day', $ofTicket);
            $em->persist((new Attachment())->setReply($reply)->setOriginalFilename('r.txt')->setStoredFilename(basename($ofReply))->setPath($ofReply));
            $em->flush();
            $this->attachment($gone, '-1 day', $shared);
            $this->attachment($kept, '-1 day', $shared);
            $this->attachment($kept, '-400 days', $old);
            $this->attachment($kept, '-400 days', $foreign);

            $this->purge([]);

            self::assertFileDoesNotExist($ofTicket);
            self::assertFileDoesNotExist($ofReply);
            self::assertFileDoesNotExist($old);
            self::assertFileExists($shared);
            self::assertFileExists($foreign);
            self::assertStringContainsString('1 attachment file(s) were left', $this->console->getDisplay());
            self::assertSame(1, $this->rows(Ticket::class));
            self::assertSame(1, $this->rows(Attachment::class));
        } finally {
            array_map(unlink(...), glob($root.'/*') ?: []);
            rmdir($root);
        }
    }

    public function testAnAttachmentGoesWithTheTicketItsReplyIsOn(): void
    {
        $root = sys_get_temp_dir().'/escalated-purge-'.bin2hex(random_bytes(6));
        $storage = new LocalFileAttachmentStorage($root);
        $em = self::entityManager();
        $gone = $this->ticket(Ticket::STATUS_CLOSED, null);
        $gone->setDeletedAt(new \DateTimeImmutable('-31 days'));
        $kept = $this->ticket(Ticket::STATUS_OPEN, null);
        $files = [];
        // As merges left them: the reply moved, its attachment did not.
        foreach ([[$gone, $kept], [$kept, $gone]] as [$from, $to]) {
            $em->persist($reply = (new Reply())->setTicket($to)->setBody('Moved'));
            $files[] = $file = $storage->put('a.txt', 'x', 'text/plain');
            $em->persist((new Attachment())->setTicket($from)->setReply($reply)->setOriginalFilename('a.txt')->setStoredFilename(basename($file))->setPath($file));
        }
        $em->flush();

        try {
            $this->purge([]);

            self::assertFileExists($files[0]);
            self::assertFileDoesNotExist($files[1]);
            $em->clear();
            $left = $em->getRepository(Attachment::class)->findAll();
            self::assertSame([$files[0]], array_map(static fn (Attachment $a): string => $a->getPath(), $left));
            self::assertSame($kept->getId(), $left[0]->getTicket()?->getId());
            self::assertSame(1, $this->rows(Ticket::class));
        } finally {
            array_map(unlink(...), glob($root.'/*') ?: []);
            rmdir($root);
        }
    }

    public function testAnAttachmentOfAMovedReplyIsKeptWhenBothTicketsGoAndItsFileCannotBeDeleted(): void
    {
        $em = self::entityManager();
        $source = $this->ticket(Ticket::STATUS_CLOSED, null);
        $target = $this->ticket(Ticket::STATUS_CLOSED, null);
        $source->setDeletedAt(new \DateTimeImmutable('-31 days'));
        $target->setDeletedAt(new \DateTimeImmutable('-31 days'));
        $em->persist($reply = (new Reply())->setTicket($target)->setBody('Moved'));
        $em->persist((new Attachment())->setTicket($source)->setReply($reply)->setOriginalFilename('a.txt')->setStoredFilename('a.txt')->setPath('a'));
        $em->flush();
        $remover = $this->createMock(AttachmentRemover::class);
        $remover->method('remove')->willReturnCallback(static fn (array $ids): array => array_fill_keys($ids, AttachmentRemover::FAILED));

        $this->retention($remover)->purge();

        $em->clear();
        self::assertNull($em->find(Ticket::class, $source->getId()));
        $left = $em->getRepository(Attachment::class)->findAll();
        self::assertCount(1, $left);
        self::assertSame($target->getId(), $left[0]->getTicket()?->getId());
    }

    public function testFilesOfATicketAreDeletedWhileTheTicketIsLocked(): void
    {
        $em = self::entityManager();
        $gone = $this->ticket(Ticket::STATUS_CLOSED, null);
        $gone->setDeletedAt(new \DateTimeImmutable('-31 days'));
        $this->attachment($gone, '-1 day', 'a');
        // SQLite has no row locks: this shows the transaction that holds them.
        $locked = false;
        $remover = $this->createMock(AttachmentRemover::class);
        $remover->method('remove')->willReturnCallback(static function (array $ids) use (&$locked, $em): array {
            $locked = $em->getConnection()->isTransactionActive();

            return array_fill_keys($ids, AttachmentRemover::DELETED);
        });

        self::assertSame(1, $this->retention($remover)->purge()['grace_expired']);
        self::assertTrue($locked);
        self::assertSame(0, $this->rows(Ticket::class));
    }

    public function testExpiredAttachmentsAreDeletedInBatches(): void
    {
        $this->set('retention_attachments', '1_year');
        $ticket = $this->ticket(Ticket::STATUS_OPEN, null);
        $em = self::entityManager();
        for ($i = 0; $i < 501; ++$i) {
            $em->persist((new Attachment())->setTicket($ticket)->setOriginalFilename('a.txt')->setStoredFilename('a.txt')->setPath('a'));
        }
        $em->flush();
        $em->createQuery('UPDATE '.Attachment::class.' a SET a.createdAt = :d')->setParameter('d', new \DateTimeImmutable('-400 days'))->execute();
        $batches = [];
        $remover = $this->createMock(AttachmentRemover::class);
        // All but one fail, so stay in the table.
        $remover->method('remove')->willReturnCallback(static function (array $ids) use (&$batches): array {
            $batches[] = \count($ids);

            return [$ids[0] => 1 === \count($ids) ? AttachmentRemover::DELETED : AttachmentRemover::FAILED] + array_fill_keys($ids, AttachmentRemover::FAILED);
        });

        $result = $this->retention($remover)->purge();

        self::assertSame([500, 1], $batches);
        self::assertSame([1, 500], [$result['attachments'], $result['files_failed']]);
    }

    public function testAttachmentsWithoutAFileAreNotLookedUp(): void
    {
        $ticket = $this->ticket(Ticket::STATUS_OPEN, null);
        $this->attachment($ticket, '-1 day', '');
        $this->attachment($ticket, '-1 day', '');
        $em = new class(self::entityManager()) extends EntityManagerDecorator {
            public int $queries = 0;

            public function createQueryBuilder(): QueryBuilder
            {
                ++$this->queries;

                return parent::createQueryBuilder();
            }
        };
        $id = (int) $em->createQuery('SELECT MIN(a.id) FROM '.Attachment::class.' a')->getSingleScalarResult();

        self::assertSame([$id => AttachmentRemover::DELETED], (new AttachmentRemover($em))->remove([$id]));
        // One lookup by id and one delete.
        self::assertSame(2, $em->queries);
        self::assertSame(1, $this->rows(Attachment::class));
    }

    public function testATicketWhoseFileCannotBeDeletedWaitsForTheNextPurge(): void
    {
        $storage = new class implements \Escalated\Symfony\Mail\Inbound\RemovableAttachmentStorageInterface {
            public bool $broken = true;
            public int $calls = 0;
            /** @var list<string> */
            public array $deleted = [];

            public function name(): string
            {
                return 's3';
            }

            public function put(string $filename, string $content, string $contentType): string
            {
                return $filename;
            }

            public function delete(string $path): void
            {
                ++$this->calls;
                if ($this->broken) {
                    throw new \RuntimeException('unreachable');
                }
                $this->deleted[] = $path;
            }
        };
        $em = self::entityManager();
        $settings = self::getContainer()->get(SettingsService::class);
        \assert($settings instanceof SettingsService);
        $retention = new DataRetentionService($em, $settings, new AttachmentRemover($em, [$storage]));
        $gone = $this->ticket(Ticket::STATUS_OPEN, null);
        $gone->setDeletedAt(new \DateTimeImmutable('-31 days'));
        // Past its own retention as well: tried and counted once per purge.
        $this->set('retention_attachments', '1_year');
        $this->attachment($gone, '-400 days', 'a');
        $em->createQuery('UPDATE '.Attachment::class." a SET a.disk = 's3'")->execute();

        $result = $retention->purge();
        self::assertSame([0, 1], [$result['grace_expired'], $result['files_failed']]);
        self::assertSame(1, $storage->calls);
        self::assertSame(1, $this->rows(Ticket::class));
        self::assertSame(1, $this->rows(Attachment::class));

        $storage->broken = false;
        self::assertSame(1, $retention->purge()['grace_expired']);
        self::assertSame(['a'], $storage->deleted);
        self::assertSame(0, $this->rows(Ticket::class));
    }

    public function testAnAttachmentStaysWhenItsDirectoryCannotBeReached(): void
    {
        $root = sys_get_temp_dir().'/escalated-purge-'.bin2hex(random_bytes(6));
        $path = (new LocalFileAttachmentStorage($root))->put('a.txt', 'x', 'text/plain');
        $this->attachment($this->ticket(Ticket::STATUS_OPEN, null), '-1 day', $path);
        $em = self::entityManager();
        $id = (int) $em->createQuery('SELECT a.id FROM '.Attachment::class.' a')->getSingleScalarResult();
        $remover = new AttachmentRemover($em);

        rename($root, $root.'-away');
        try {
            self::assertSame([$id => AttachmentRemover::FAILED], $remover->remove([$id]));
            self::assertSame(1, $this->rows(Attachment::class));
        } finally {
            rename($root.'-away', $root);
            unlink($path);
        }

        // Back, and the file is not in it.
        self::assertSame([$id => AttachmentRemover::DELETED], $remover->remove([$id]));
        self::assertSame(0, $this->rows(Attachment::class));
        rmdir($root);
    }

    public function testFilesUnderARelativeRootAreFoundFromAnyWorkingDirectory(): void
    {
        $project = sys_get_temp_dir().'/escalated-purge-'.bin2hex(random_bytes(6));
        mkdir($project.'/public', 0o755, true);
        $ticket = $this->ticket(Ticket::STATUS_OPEN, null);
        $cwd = (string) getcwd();
        $files = [];
        try {
            // Stored by a command, by a web request, and with a full root.
            foreach ([[$project, 'files'], [$project.'/public', 'files'], [$project.'/public', '../shared'], [$cwd, $project.'/full']] as [$directory, $root]) {
                chdir($directory);
                $path = (new LocalFileAttachmentStorage($root))->put('a.txt', 'x', 'text/plain');
                $files[] = (string) realpath($path);
                $this->attachment($ticket, '-1 day', $path);
            }
            $this->attachment($ticket, '-1 day', 'elsewhere/20261230000000-000000-a.txt');
        } finally {
            chdir($cwd);
        }
        $em = self::entityManager();
        $ids = array_map('intval', $em->createQuery('SELECT a.id FROM '.Attachment::class.' a ORDER BY a.id')->getSingleColumnResult());

        $deleted = AttachmentRemover::DELETED;
        self::assertSame(
            array_combine($ids, [$deleted, $deleted, $deleted, $deleted, AttachmentRemover::FILE_LEFT]),
            (new AttachmentRemover($em, [], $project))->remove($ids),
        );
        array_map(self::assertFileDoesNotExist(...), $files);
        array_map(rmdir(...), [$project.'/files', $project.'/public/files', $project.'/shared', $project.'/full', $project.'/public', $project]);
    }

    public function testFilesInUseAreLookedUpOncePerBatch(): void
    {
        $ticket = $this->ticket(Ticket::STATUS_OPEN, null);
        // The last two share a file, which goes with the second of them.
        foreach (['a', 'b', 'c', 'd', 'd'] as $path) {
            $this->attachment($ticket, '-1 day', $path);
        }
        $em = new class(self::entityManager()) extends EntityManagerDecorator {
            public int $queries = 0;

            public function createQueryBuilder(): QueryBuilder
            {
                ++$this->queries;

                return parent::createQueryBuilder();
            }
        };
        $ids = array_map('intval', $em->createQuery('SELECT a.id FROM '.Attachment::class.' a ORDER BY a.id')->getSingleColumnResult());

        $left = AttachmentRemover::FILE_LEFT;
        self::assertSame(array_combine($ids, [$left, $left, $left, AttachmentRemover::DELETED, $left]), (new AttachmentRemover($em))->remove($ids));
        // Two lookups and a delete for each.
        self::assertSame(2 + 5, $em->queries);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function purge(array $options): void
    {
        $exitCode = $this->console->run(['command' => 'escalated:purge-expired'] + $options, ['interactive' => false]);
        self::assertSame(0, $exitCode, $this->console->getDisplay());
    }

    private function retention(AttachmentRemover $remover): DataRetentionService
    {
        $settings = self::getContainer()->get(SettingsService::class);
        \assert($settings instanceof SettingsService);

        return new DataRetentionService(self::entityManager(), $settings, $remover);
    }

    private function set(string $key, string $value): void
    {
        $settings = self::getContainer()->get(SettingsService::class);
        \assert($settings instanceof SettingsService);
        $settings->set($key, $value);
    }

    private function ticket(string $status, ?\DateTimeImmutable $closedAt): Ticket
    {
        $ticket = (new Ticket())
            ->setSubject('Retention')
            ->setReference('ESC-P'.bin2hex(random_bytes(4)))
            ->setStatus($status)
            ->setClosedAt($closedAt);
        $em = self::entityManager();
        $em->persist($ticket);
        $em->flush();

        return $ticket;
    }

    private function attachment(Ticket $ticket, string $age, string $path = 'a.txt'): void
    {
        $em = self::entityManager();
        $attachment = (new Attachment())->setTicket($ticket)->setOriginalFilename('a.txt')->setStoredFilename(basename($path))->setPath($path);
        $em->persist($attachment);
        $em->flush();
        $em->createQuery('UPDATE '.Attachment::class.' a SET a.createdAt = :d WHERE a.id = :id')->setParameter('d', new \DateTimeImmutable($age))->setParameter('id', $attachment->getId())->execute();
    }

    private function auditLog(string $age): void
    {
        $em = self::entityManager();
        $log = (new AuditLog())->setAction('updated')->setEntityType('ticket');
        $em->persist($log);
        $em->flush();
        $em->createQuery('UPDATE '.AuditLog::class.' a SET a.createdAt = :d WHERE a.id = :id')->setParameter('d', new \DateTimeImmutable($age))->setParameter('id', $log->getId())->execute();
    }

    /**
     * @param class-string $class
     */
    private function rows(string $class, ?string $where = null): int
    {
        $qb = self::entityManager()->createQueryBuilder()->select('COUNT(r)')->from($class, 'r');
        if (null !== $where) {
            $qb->where('r.'.$where);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}
