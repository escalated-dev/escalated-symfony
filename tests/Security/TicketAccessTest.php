<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\ChatRoutingRule;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\ChatRoutingService;
use PHPUnit\Framework\TestCase;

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
