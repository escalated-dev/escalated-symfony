<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Escalated\Symfony\Broadcasting\BroadcasterInterface;
use Escalated\Symfony\Broadcasting\TicketBroadcastSubscriber;
use Escalated\Symfony\Doctrine\UserIdType;
use Escalated\Symfony\Dto\SkillWriteInput;
use Escalated\Symfony\Entity\ChatRoutingRule;
use Escalated\Symfony\Entity\ChatSession;
use Escalated\Symfony\Entity\Macro;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TwoFactor;
use Escalated\Symfony\Service\ChatRoutingService;
use Escalated\Symfony\Service\ChatSessionService;
use Escalated\Symfony\Service\MacroService;
use Escalated\Symfony\Service\TicketService;
use Escalated\Symfony\Service\TwoFactorService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Hosts with UUID/string user keys (ESCALATED_USER_KEY_TYPE=uuid|string)
 * must be able to use live chat, macros, skills, two-factor and agent
 * broadcast channels: these took `int` user keys and threw a TypeError, cast
 * the id to 0, or rejected it outright.
 */
class StringUserKeyTest extends TestCase
{
    private const UUID = '0192b7a4-5c1e-7d2f-8a3b-4c5d6e7f8a9b';

    private string|false $previousKeyType;

    protected function setUp(): void
    {
        $this->previousKeyType = getenv('ESCALATED_USER_KEY_TYPE');
        $_ENV['ESCALATED_USER_KEY_TYPE'] = 'uuid';
        putenv('ESCALATED_USER_KEY_TYPE=uuid');
    }

    protected function tearDown(): void
    {
        unset($_ENV['ESCALATED_USER_KEY_TYPE']);
        false === $this->previousKeyType
            ? putenv('ESCALATED_USER_KEY_TYPE')
            : putenv('ESCALATED_USER_KEY_TYPE='.$this->previousKeyType);
    }

    public function testChatAcceptMessageAndEndKeepAUuidAgentKey(): void
    {
        $ticket = (new Ticket())->setSubject('Chat');
        $session = new ChatSession();
        $session->setTicket($ticket);

        $tickets = $this->createMock(TicketService::class);
        $tickets->expects($this->once())->method('addReply')
            ->with($ticket, self::UUID, 'Hi', false, 'App\\User')
            ->willReturn((new Reply())->setBody('Hi'));

        $service = new ChatSessionService(
            $this->createMock(EntityManagerInterface::class),
            $tickets,
            $this->createMock(ChatRoutingService::class),
            $this->createMock(BroadcasterInterface::class),
        );

        $service->assignAgent($session, self::UUID);
        $this->assertSame(self::UUID, $session->getAgentId());
        $this->assertSame(self::UUID, $ticket->getAssignedTo());

        $service->sendMessage($session, 'Hi', self::UUID, 'App\\User');

        $service->endSession($session, self::UUID);
        $this->assertSame(self::UUID, $ticket->getChatMetadata()['ended_by']);
    }

    public function testChatRoutingKeepsUuidAgentIds(): void
    {
        $routing = new class($this->createMock(EntityManagerInterface::class)) extends ChatRoutingService {
            public function getAgentActiveChatCount(int|string $agentId): int
            {
                return 0;
            }

            public function onlineAgents(array $agentIds): array
            {
                return $agentIds;
            }
        };
        $rule = (new ChatRoutingRule())->setAgentIds([self::UUID])->setMaxConcurrentChats(3);

        $agent = (new \ReflectionMethod(ChatRoutingService::class, 'evaluateRule'))->invoke($routing, $rule, null);

        $this->assertSame(self::UUID, $agent);
    }

    public function testMacroRepliesAreAuthoredByAUuidAgent(): void
    {
        $persisted = [];
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$persisted): void {
            $persisted[] = $entity;
        });
        $macro = new Macro();
        $macro->setActions([['type' => 'add_reply', 'value' => 'From a macro']]);

        (new MacroService($em, new NullLogger()))->apply($macro, new Ticket(), self::UUID);

        $this->assertCount(1, $persisted);
        $this->assertInstanceOf(Reply::class, $persisted[0]);
        $this->assertSame(self::UUID, $persisted[0]->getAuthorId());
    }

    public function testMacroAndCannedResponseCreatorsKeepAUuidKey(): void
    {
        $this->assertSame(self::UUID, (new Macro())->setCreatedBy(self::UUID)->getCreatedBy());
        $this->assertSame(self::UUID, (new \Escalated\Symfony\Entity\CannedResponse())->setCreatedBy(self::UUID)->getCreatedBy());
    }

    public function testSkillAgentsAcceptUuidUserIds(): void
    {
        $dto = SkillWriteInput::fromPayload([
            'name' => 'Networking',
            'agents' => [['user_id' => self::UUID, 'proficiency' => 4]],
        ]);

        $this->assertSame([['user_id' => self::UUID, 'proficiency' => 4]], $dto->agents);
    }

    public function testTwoFactorAcceptsAUuidUserKey(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->exactly(2))->method('findOneBy')
            ->with($this->callback(static fn (array $criteria): bool => self::UUID === $criteria['userId']))
            ->willReturn(null);
        $metadata = $this->createMock(ClassMetadata::class);
        $metadata->method('getFieldNames')->willReturn(['userId']);
        $metadata->method('getColumnName')->willReturn('user_id');
        $metadata->method('getTypeOfField')->willReturn(UserIdType::NAME);
        $metadata->method('getFieldValue')->willReturnCallback(static fn (TwoFactor $row): int|string => $row->getUserId());
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->expects($this->once())->method('insert')
            ->with('escalated_two_factors', ['user_id' => self::UUID], ['user_id' => UserIdType::NAME]);
        $connection->method('getDatabasePlatform')->willReturn(new \Doctrine\DBAL\Platforms\PostgreSQLPlatform());
        $connection->method('transactional')->willReturnCallback(static fn (\Closure $do): mixed => $do($connection));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->with(TwoFactor::class)->willReturn($repository);
        $em->method('getClassMetadata')->willReturn($metadata);
        $em->method('getUnitOfWork')->willReturn($this->createMock(\Doctrine\ORM\UnitOfWork::class));
        $tables = $this->createMock(\Doctrine\ORM\Mapping\QuoteStrategy::class);
        $tables->method('getTableName')->willReturn('escalated_two_factors');
        $configuration = $this->createMock(\Doctrine\ORM\Configuration::class);
        $configuration->method('getQuoteStrategy')->willReturn($tables);
        $em->method('getConfiguration')->willReturn($configuration);
        $em->method('getConnection')->willReturn($connection);
        // Nothing is locked for a user without rows.
        $em->expects($this->never())->method('createQueryBuilder');
        $service = new TwoFactorService($em, new \Escalated\Symfony\Security\SecretSealer('test-secret'));

        $service->begin(self::UUID);
        $this->assertNull($service->confirmedFor(self::UUID));
    }

    public function testMentionsAcceptAUuidUserKey(): void
    {
        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->expects($this->once())->method('fetchAllAssociative')
            ->with($this->anything(), [self::UUID])
            ->willReturn([]);
        $connection->expects($this->once())->method('executeStatement')
            ->with($this->anything(), $this->callback(static fn (array $params): bool => self::UUID === end($params)));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);
        $service = new \Escalated\Symfony\Service\MentionService($em);

        $this->assertSame([], $service->unreadMentions(self::UUID));
        $service->markAsRead([1], self::UUID);
    }

    public function testAgentBroadcastChannelUsesTheUuidKey(): void
    {
        $this->assertSame('agent.'.self::UUID, TicketBroadcastSubscriber::channelForAgent(self::UUID));
        $this->assertSame('agent.7', TicketBroadcastSubscriber::channelForAgent(7));
    }
}
