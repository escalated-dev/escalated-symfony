<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Agent;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Events;
use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\ChatSession;
use Escalated\Symfony\Service\ChatSessionService;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;

/** Two connections to one SQLite file, where row locks do not exist. */
final class ChatAcceptRaceTest extends EscalatedWebTestCase
{
    private string $file;

    private mixed $previousUrl;

    protected function setUp(): void
    {
        $this->file = str_replace('\\', '/', sys_get_temp_dir()).'/escalated-chat-'.bin2hex(random_bytes(6)).'.sqlite';
        $this->previousUrl = $_SERVER['ESCALATED_TEST_DATABASE_URL'] ?? null;
        $_SERVER['ESCALATED_TEST_DATABASE_URL'] = 'sqlite:///'.$this->file;
    }

    protected function tearDown(): void
    {
        static::entityManager()->getConnection()->close();
        parent::tearDown();
        unset($_SERVER['ESCALATED_TEST_DATABASE_URL']);
        if (null !== $this->previousUrl) {
            $_SERVER['ESCALATED_TEST_DATABASE_URL'] = $this->previousUrl;
        }
        gc_collect_cycles();
        array_map(static fn (string $file): bool => @unlink($file), glob($this->file.'*') ?: []);
    }

    public function testNobodyElseTakesAChatWhileItIsBeingAccepted(): void
    {
        static::clientWithSchema();
        $em = static::entityManager();
        $em->getConnection()->executeQuery('PRAGMA journal_mode = WAL')->fetchOne();
        $em->persist($agent = new TestUser('agent@example.com'));
        $em->flush();
        $em->persist((new AgentProfile())->setUserId((int) $agent->getId()));
        $em->flush();
        $service = static::getContainer()->get(ChatSessionService::class);
        \assert($service instanceof ChatSessionService);
        $session = $service->startSession(['guest_name' => 'Visitor', 'message' => 'Hello'])['session'];

        $table = $em->getClassMetadata(ChatSession::class)->getTableName();
        $other = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->file]);
        $other->executeStatement('PRAGMA busy_timeout = 0');
        // Another agent tries between the check and the assignment.
        $rival = new class(static fn () => $other->update($table, ['status' => ChatSession::STATUS_ACTIVE, 'agent_id' => 999], ['id' => $session->getId()])) {
            public int $refused = 0;

            public function __construct(private readonly \Closure $take)
            {
            }

            public function onFlush(): void
            {
                try {
                    ($this->take)();
                } catch (\Doctrine\DBAL\Exception) {
                    ++$this->refused;
                }
            }
        };
        $em->getEventManager()->addEventListener(Events::onFlush, $rival);

        try {
            self::assertTrue($service->acceptChat($session, (int) $agent->getId()));
        } finally {
            $em->getEventManager()->removeEventListener(Events::onFlush, $rival);
        }
        self::assertGreaterThan(0, $rival->refused);
        self::assertEquals($agent->getId(), $other->fetchOne("SELECT agent_id FROM {$table}"));
        $other->close();
    }
}
