<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Security;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\ChatRoutingRule;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\ChatRoutingService;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Types\UlidType;
use Symfony\Bridge\Doctrine\Types\UuidType;

final class TicketAccessTest extends TestCase
{
    public function testAKeyTheHostCannotHaveIsNotLookedUp(): void
    {
        self::assertFalse($this->accessWithoutQueries()->canAssign(new Ticket(), 'jane@example.com'));
        self::assertFalse($this->accessWithoutQueries()->canAssign(new Ticket(), 99999999999));
        self::assertTrue(UserKeyResolver::isPossible(7));

        $previous = $_ENV['ESCALATED_USER_KEY_TYPE'] ?? null;
        try {
            foreach (['uuid', 'string'] as $type) {
                $_ENV['ESCALATED_USER_KEY_TYPE'] = $type;
                self::assertTrue(UserKeyResolver::isPossible('0b9f3a52-7c1d-4e8a-9f60-2d1c5e7a8b34'));
                self::assertTrue(UserKeyResolver::isPossible('01JABCDEFGHJKMNPQRSTVWXYZ0'));
                self::assertSame('string' === $type, UserKeyResolver::isPossible('customer@example.com'));
                self::assertSame('string' === $type, UserKeyResolver::isPossible('42'));
            }
        } finally {
            unset($_ENV['ESCALATED_USER_KEY_TYPE']);
            if (null !== $previous) {
                $_ENV['ESCALATED_USER_KEY_TYPE'] = $previous;
            }
        }
    }

    /** @return iterable<string, array{string, int|string, bool}> */
    public static function hostKeys(): iterable
    {
        $ulid = '01JABCDEFGHJKMNPQRSTVWXYZ0';
        $uuid = '0b9f3a52-7c1d-4e8a-9f60-2d1c5e7a8b34';
        yield 'guid column, UUID' => ['guid', $uuid, true];
        yield 'guid column, ULID' => ['guid', $ulid, false];
        yield 'ulid column, ULID' => ['ulid', $ulid, true];
        yield 'uuid column, UUID' => ['uuid', $uuid, true];
        yield 'uuid column, other text' => ['uuid', 'customer@example.com', false];
        yield 'string column, ULID' => ['string', $ulid, true];
        yield 'integer column, number' => ['integer', '7', true];
        yield 'integer column, ULID' => ['integer', $ulid, false];
        yield 'integer column, number too large' => ['integer', 2147483648, false];
        yield 'bigint column, large number' => ['bigint', 2147483648, true];
    }

    #[DataProvider('hostKeys')]
    public function testOnlyAKeyTheHostColumnCanHoldIsLookedUp(string $type, int|string $key, bool $queried): void
    {
        foreach (['ulid' => UlidType::class, 'uuid' => UuidType::class] as $name => $class) {
            if (!Type::hasType($name)) {
                Type::addType($name, $class);
            }
        }
        $metadata = new ClassMetadata(TestUser::class);
        $metadata->mapField(['fieldName' => 'id', 'type' => $type, 'id' => true]);
        $users = $this->createMock(EntityRepository::class);
        $users->expects($queried ? self::once() : self::never())->method('findOneBy')->with(['id' => $key])->willReturn(null);
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getClassMetadata')->willReturn($metadata);
        $em->method('getRepository')->willReturn($users);
        $em->method('getConnection')->willReturn($connection);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);

        self::assertNull((new TicketAccess($em, new UserKeyResolver($em), $registry, userClass: TestUser::class))->findUser($key));
    }

    public function testANumericStringIsAnIntegerKey(): void
    {
        $agents = $this->createMock(EntityRepository::class);
        $agents->method('findOneBy')->willReturnCallback(static fn (array $by): ?AgentProfile => ['userId' => 42] === $by ? new AgentProfile() : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($agents);
        $access = new TicketAccess($em, new UserKeyResolver($em), $this->createMock(ManagerRegistry::class));

        self::assertTrue($access->canAssign(new Ticket(), '42'));
    }

    public function testRoutingDoesNotLookUpOnlineAgentsAgain(): void
    {
        $routing = new class($this->createMock(EntityManagerInterface::class), $this->accessWithoutQueries()) extends ChatRoutingService {
            public function getAgentActiveChatCount(int|string $agentId): int
            {
                return 0;
            }

            public function onlineAgents(array $agentIds): array
            {
                return $agentIds;
            }
        };
        $rule = (new ChatRoutingRule())->setAgentIds([7])->setMaxConcurrentChats(3);

        self::assertSame(7, (new \ReflectionMethod(ChatRoutingService::class, 'evaluateRule'))->invoke($routing, $rule, new Ticket()));
    }

    private function accessWithoutQueries(): TicketAccess
    {
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');

        return new TicketAccess($em, new UserKeyResolver($em), $this->createMock(ManagerRegistry::class));
    }
}
