<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Command;

use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Escalated\Symfony\Command\DispatchNewslettersCommand;
use Escalated\Symfony\Entity\Contact;
use Escalated\Symfony\Entity\Newsletter\Newsletter;
use Escalated\Symfony\Entity\Newsletter\NewsletterDelivery;
use Escalated\Symfony\Entity\Newsletter\NewsletterList;
use Escalated\Symfony\Entity\Newsletter\NewsletterListMember;
use Escalated\Symfony\Entity\Newsletter\NewsletterTemplate;
use Escalated\Symfony\Service\Newsletter\BounceSuppressionStore;
use Escalated\Symfony\Service\Newsletter\ContactSegmentResolver;
use Escalated\Symfony\Service\Newsletter\NewsletterDispatcher;
use Escalated\Symfony\Service\Newsletter\NewsletterPlanner;
use Escalated\Symfony\Service\Newsletter\NewsletterRenderer;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

final class DispatchNewslettersCommandTest extends EscalatedWebTestCase
{
    public function testANewsletterIsStartedOnlyWhileItIsStillScheduled(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $ids = [];
        foreach (['First', 'Second'] as $subject) {
            $newsletter = (new Newsletter())->setSubject($subject)->setFromEmail('news@example.com')->setTargetListId($this->listId())
                ->setStatus('scheduled')->setScheduledAt(new \DateTime('-1 hour'));
            $em->persist($newsletter);
            $em->flush();
            $ids[] = (int) $newsletter->getId();
        }
        $table = $em->getClassMetadata(Newsletter::class)->getTableName();
        $db = $em->getConnection();

        // The second is taken back to draft after the command has loaded both.
        $planned = [];
        $planner = $this->createMock(NewsletterPlanner::class);
        $planner->method('plan')->willReturnCallback(static function (Newsletter $newsletter) use (&$planned, $db, $table, $ids): void {
            $planned[] = $newsletter->getId();
            $db->update($table, ['status' => 'draft'], ['id' => $ids[1]]);
        });
        $command = new DispatchNewslettersCommand($em, $planner, $this->createMock(NewsletterDispatcher::class), true);

        (new CommandTester($command))->execute([]);
        (new CommandTester($command))->execute([]);

        self::assertSame([$ids[0]], $planned);
        self::assertSame(['sending', 'draft'], $db->fetchFirstColumn("SELECT status FROM {$table} ORDER BY id"));
    }

    public function testADueNewsletterIsMailed(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $em->persist($list = (new NewsletterList())->setName('Readers')->setKind('static'));
        $em->persist($jane = (new Contact())->setEmail('jane@example.com'));
        $em->persist($joe = (new Contact())->setEmail('joe@example.com'));
        $em->flush();
        foreach ([$jane, $joe] as $contact) {
            $em->persist((new NewsletterListMember())->setListId((int) $list->getId())->setContactId((int) $contact->getId()));
        }
        $em->persist((new Newsletter())->setSubject('News')->setFromEmail('news@example.com')->setBodyMarkdown('Hello')
            ->setTargetListId((int) $list->getId())->setStatus('scheduled')->setScheduledAt(new \DateTime('-1 hour')));
        $em->flush();
        $em->clear();

        // Everything is real but the mailer's transport.
        $tester = new CommandTester((new Application(static::$kernel))->find('escalated:newsletters:dispatch'));
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());

        $to = array_map(static fn (RawMessage $mail): string => $mail instanceof Email ? $mail->getTo()[0]->getAddress() : '', self::getMailerMessages());
        self::assertSame(['jane@example.com', 'joe@example.com'], $to);
        $db = $em->getConnection();
        self::assertSame(['sent', 'sent'], $db->fetchFirstColumn('SELECT status FROM '.$em->getClassMetadata(NewsletterDelivery::class)->getTableName()));
        self::assertEquals(
            ['status' => 'sent', 'summary_total' => 2, 'summary_sent' => 2],
            $db->fetchAssociative('SELECT status, summary_total, summary_sent FROM '.$em->getClassMetadata(Newsletter::class)->getTableName()),
        );
    }

    public function testAMailThatFailsInItsFirstRunIsTriedAgainAfterAMinute(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $em->persist($list = (new NewsletterList())->setName('Readers')->setKind('static'));
        $em->persist($jane = (new Contact())->setEmail('jane@example.com'));
        $em->flush();
        $em->persist((new NewsletterListMember())->setListId((int) $list->getId())->setContactId((int) $jane->getId()));
        $em->persist((new Newsletter())->setSubject('News')->setFromEmail('not an address')->setBodyMarkdown('Hello')
            ->setTargetListId((int) $list->getId())->setStatus('scheduled')->setScheduledAt(new \DateTime('-1 hour')));
        $em->flush();
        $em->clear();
        $run = static fn (): int => (new CommandTester((new Application(static::$kernel))->find('escalated:newsletters:dispatch')))->execute([]);
        $table = $em->getClassMetadata(NewsletterDelivery::class)->getTableName();
        $db = $em->getConnection();

        $run();
        self::assertEquals(['pending', 1, null], $db->fetchNumeric("SELECT status, attempt_count, claimed_at FROM {$table}"));

        $db->executeStatement("UPDATE {$table} SET next_attempt_at = ?", [date('Y-m-d H:i:s', time() - 1)]);
        $run();
        self::assertEquals(['pending', 2, null], $db->fetchNumeric("SELECT status, attempt_count, claimed_at FROM {$table}"));
    }

    public function testADeliveryAnotherRunClaimedIsNotMailedAgain(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $this->deliveries('sending', ['jane@example.com', 'joe@example.com']);
        // The other run claims Jane's between this one's lookup and its claim,
        // which is the third time the table's name is asked for.
        $racing = new class($em) extends EntityManagerDecorator {
            private int $asked = 0;

            public function getClassMetadata(string $className): ClassMetadata
            {
                $metadata = parent::getClassMetadata($className);
                if (NewsletterDelivery::class === $className && 3 === ++$this->asked) {
                    $this->getConnection()->update($metadata->getTableName(), ['status' => 'queued'], ['email_at_send' => 'jane@example.com']);
                }

                return $metadata;
            }
        };
        $renderer = static::getContainer()->get(NewsletterRenderer::class);
        \assert($renderer instanceof NewsletterRenderer);
        $to = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function (Email $mail) use (&$to): void {
            $to[] = $mail->getTo()[0]->getAddress();
        });

        (new NewsletterDispatcher($racing, $mailer, $renderer, true))->dispatchBatch();

        self::assertSame(['joe@example.com'], $to);
    }

    public function testMailsSentByOverlappingRunsAreAllCounted(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $this->deliveries('sending', ['jane@example.com']);
        $renderer = static::getContainer()->get(NewsletterRenderer::class);
        \assert($renderer instanceof NewsletterRenderer);
        $db = $em->getConnection();
        $table = $em->getClassMetadata(Newsletter::class)->getTableName();
        // The other run counts its own mail while this one is sending.
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function () use ($db, $table): void {
            $db->executeStatement("UPDATE {$table} SET summary_sent = summary_sent + 1");
        });

        (new NewsletterDispatcher($em, $mailer, $renderer, true))->dispatchBatch();

        self::assertEquals(['sent', 2], $db->fetchNumeric("SELECT status, summary_sent FROM {$table}"));
    }

    public function testAMailThatCannotBeCountedIsNotSentAgain(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $this->deliveries('sending', ['jane@example.com']);
        $failing = new class($em) extends EntityManagerDecorator {
            public bool $fail = false;

            public function createQueryBuilder(): QueryBuilder
            {
                if ($this->fail) {
                    $this->fail = false;
                    throw new \RuntimeException('Lock wait timeout exceeded');
                }

                return parent::createQueryBuilder();
            }
        };
        $renderer = static::getContainer()->get(NewsletterRenderer::class);
        \assert($renderer instanceof NewsletterRenderer);
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->expects(self::once())->method('send')->willReturnCallback(static function () use ($failing): void {
            $failing->fail = true;
        });

        (new NewsletterDispatcher($failing, $mailer, $renderer, true))->dispatchBatch();

        self::assertFalse($failing->fail);
        self::assertSame('sent', $em->getConnection()->fetchOne('SELECT status FROM '.$em->getClassMetadata(NewsletterDelivery::class)->getTableName()));
    }

    public function testADraftThatStartsSendingMeanwhileIsNotDeleted(): void
    {
        $client = static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $em->persist($admin = new TestUser('admin@example.com', ['ROLE_ESCALATED_ADMIN']));
        $em->persist($newsletter = (new Newsletter())->setSubject('News')->setFromEmail('news@example.com')->setTargetListId($this->listId())->setStatus('draft'));
        $em->flush();
        $client->loginUser($admin);
        // The entity manager still holds the draft.
        $table = $em->getClassMetadata(Newsletter::class)->getTableName();
        $em->getConnection()->update($table, ['status' => 'sending'], ['id' => $newsletter->getId()]);

        $client->request('DELETE', '/support/admin/newsletters/'.$newsletter->getId());

        self::assertSame(422, $client->getResponse()->getStatusCode());
        $db = static::entityManager()->getConnection();
        self::assertFalse($db->isTransactionActive());
        self::assertSame('sending', $db->fetchOne("SELECT status FROM {$table}"));
    }

    public function testAPausedNewsletterSendsNothing(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $this->deliveries('paused', ['jane@example.com']);

        (new CommandTester((new Application(static::$kernel))->find('escalated:newsletters:dispatch')))->execute([]);

        self::assertSame([], self::getMailerMessages());
        self::assertSame(1, static::entityManager()->getRepository(NewsletterDelivery::class)->count(['status' => 'pending']));
    }

    /** PostgreSQL and MySQL refuse a newsletter whose list does not exist. */
    private function listId(): int
    {
        $em = static::entityManager();
        $em->persist($list = (new NewsletterList())->setName('Readers')->setKind('static'));
        $em->flush();

        return (int) $list->getId();
    }

    /** @param list<string> $emails */
    private function deliveries(string $status, array $emails): void
    {
        $em = static::entityManager();
        $em->persist($newsletter = (new Newsletter())->setSubject('News')->setFromEmail('news@example.com')->setBodyMarkdown('Hello')->setTargetListId($this->listId())->setStatus($status));
        $em->flush();
        foreach ($emails as $email) {
            $em->persist($contact = (new Contact())->setEmail($email));
            $em->flush();
            $em->persist((new NewsletterDelivery())->setNewsletterId((int) $newsletter->getId())->setContactId((int) $contact->getId())
                ->setEmailAtSend($email)->setTrackingToken(bin2hex(random_bytes(20))));
        }
        $em->flush();
        $em->clear();
    }

    public function testANewsletterSentAtOnceIsStoredWithItsDeliveries(): void
    {
        $client = static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $em->persist($admin = new TestUser('admin@example.com', ['ROLE_ESCALATED_ADMIN']));
        $em->persist($list = (new NewsletterList())->setName('Readers')->setKind('static'));
        $em->flush();
        $client->loginUser($admin);
        $planned = null;
        $planner = $this->createMock(NewsletterPlanner::class);
        $planner->method('plan')->willReturnCallback(static function () use (&$planned, $em): void {
            $planned = $em->getConnection()->isTransactionActive();
        });
        static::getContainer()->set(NewsletterPlanner::class, $planner);

        $previous = $_ENV['MAILER_DSN'] ?? null;
        $_ENV['MAILER_DSN'] = 'smtp://localhost';
        try {
            $client->request('POST', '/support/admin/newsletters', [
                'subject' => 'News', 'from_email' => 'news@example.com', 'target_list_id' => $list->getId(), 'status' => 'sending', 'body_markdown' => 'Hello',
            ]);
        } finally {
            unset($_ENV['MAILER_DSN']);
            if (null !== $previous) {
                $_ENV['MAILER_DSN'] = $previous;
            }
        }

        self::assertSame(302, $client->getResponse()->getStatusCode(), (string) $client->getResponse()->getContent());
        self::assertTrue($planned);
    }

    public function testANewsletterThatCannotBePlannedDoesNotStopTheOthers(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        foreach (['Broken', 'Closes', 'Fine'] as $subject) {
            $em->persist((new Newsletter())->setSubject($subject)->setFromEmail('news@example.com')->setTargetListId($this->listId())
                ->setStatus('scheduled')->setScheduledAt(new \DateTime('-1 hour')));
        }
        $em->flush();
        $em->clear();

        $planner = $this->createMock(NewsletterPlanner::class);
        $planner->method('plan')->willReturnCallback(static function (Newsletter $newsletter) use ($em): void {
            $newsletter->setSummaryTotal(9);
            if ('Closes' === $newsletter->getSubject()) {
                // What a failed flush does.
                $em->close();
            }
            if ('Fine' !== $newsletter->getSubject()) {
                throw new \RuntimeException('no such function');
            }
            $em->flush();
        });
        $dispatcher = $this->createMock(NewsletterDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchBatch')->willReturnCallback(static fn () => $em->flush());
        $registry = static::getContainer()->get('doctrine');
        \assert($registry instanceof ManagerRegistry);
        $tester = new CommandTester(new DispatchNewslettersCommand($em, $planner, $dispatcher, true, $registry));

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('could not be planned: no such function', $tester->getDisplay());
        $table = $em->getClassMetadata(Newsletter::class)->getTableName();
        self::assertEquals(
            [['Broken', 'scheduled', 0], ['Closes', 'scheduled', 0], ['Fine', 'sending', 9]],
            $em->getConnection()->fetchAllNumeric("SELECT subject, status, summary_total FROM {$table} ORDER BY id"),
        );
    }

    public function testLargeNewslettersArePlannedOneAfterTheOther(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $em->persist($list = (new NewsletterList())->setName('Readers')->setKind('static'));
        $contacts = [];
        for ($i = 0; $i < 500; ++$i) {
            $em->persist($contacts[] = (new Contact())->setEmail("reader{$i}@example.com"));
        }
        $em->flush();
        foreach ($contacts as $contact) {
            $em->persist((new NewsletterListMember())->setListId((int) $list->getId())->setContactId((int) $contact->getId()));
        }
        foreach (['First', 'Second'] as $subject) {
            $em->persist((new Newsletter())->setSubject($subject)->setFromEmail('news@example.com')->setTargetListId((int) $list->getId())
                ->setStatus('scheduled')->setScheduledAt(new \DateTime('-1 hour')));
        }
        $em->flush();
        $em->clear();

        $planner = new NewsletterPlanner($em, new ContactSegmentResolver($em), $this->sendsToAll());
        $dispatcher = $this->createMock(NewsletterDispatcher::class);
        $dispatcher->expects(self::once())->method('dispatchBatch');
        (new CommandTester(new DispatchNewslettersCommand($em, $planner, $dispatcher, true)))->execute([]);

        $table = $em->getClassMetadata(Newsletter::class)->getTableName();
        self::assertEquals(
            [['status' => 'sending', 'summary_total' => 500], ['status' => 'sending', 'summary_total' => 500]],
            $em->getConnection()->fetchAllAssociative("SELECT status, summary_total FROM {$table} ORDER BY id"),
        );
    }

    private function sendsToAll(): BounceSuppressionStore
    {
        $bounces = $this->createMock(BounceSuppressionStore::class);
        $bounces->method('filterSendable')->willReturnArgument(0);

        return $bounces;
    }

    public function testNewslettersAndWhatBelongsToThemCanBeSaved(): void
    {
        static::clientWithSchema(['escalated' => ['enable_newsletters' => true]]);
        $em = static::entityManager();
        $at = new \DateTime('2030-01-02 03:04:05');
        $contact = (new Contact())->setEmail('jane@example.com')->setMarketingOptOutAt($at);
        $list = (new NewsletterList())->setName('Readers');
        $template = (new NewsletterTemplate())->setName('Plain');
        $newsletter = (new Newsletter())->setSubject('News')->setFromEmail('news@example.com')->setTargetListId($this->listId())
            ->setScheduledAt($at)->setSentAt($at);
        foreach ([$contact, $list, $template, $newsletter] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();

        $saved = $em->getRepository(Newsletter::class)->findOneBy(['subject' => 'News']);
        self::assertEquals($at, $saved->getScheduledAt());
        self::assertEquals($at, $em->getRepository(Contact::class)->findOneBy(['email' => 'jane@example.com'])->getMarketingOptOutAt());
        $saved->setSubject('Changed');
        $em->flush();
        self::assertSame(1, $em->getRepository(Newsletter::class)->count(['subject' => 'Changed']));
    }
}
