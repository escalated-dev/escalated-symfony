<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Workflow;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Automation;
use Escalated\Symfony\Entity\DelayedAction;
use Escalated\Symfony\Entity\EscalationRule;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\Workflow;
use Escalated\Symfony\Entity\WorkflowLog;
use Escalated\Symfony\Service\AutomationRunner;
use Escalated\Symfony\Service\EscalationService;
use Escalated\Symfony\Service\WorkflowEngine;
use Escalated\Symfony\Tests\Kernel\EscalatedKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Automations, escalation rules and workflows assign tickets to staff only,
 * as people do through the ticket pages and the API.
 */
final class RulesAssignStaffOnlyTest extends EscalatedKernelTestCase
{
    private const AGENT = 7;
    private const CUSTOMER = 8;

    protected function setUp(): void
    {
        self::bootKernel();
        self::createSchema();
        self::entityManager()->persist((new AgentProfile())->setUserId(self::AGENT));
        self::entityManager()->flush();
    }

    /** @return iterable<string, array{string}> */
    public static function engines(): iterable
    {
        yield 'automation' => ['automation'];
        yield 'escalation rule' => ['escalation'];
        yield 'workflow' => ['workflow'];
    }

    #[DataProvider('engines')]
    public function testAStaffMemberGetsTheTicket(string $engine): void
    {
        self::assertSame(self::AGENT, $this->assigneeAfter($engine, (string) self::AGENT));
    }

    #[DataProvider('engines')]
    public function testSomeoneWhoIsNotStaffDoesNot(string $engine): void
    {
        self::assertNull($this->assigneeAfter($engine, (string) self::CUSTOMER));
    }

    #[DataProvider('engines')]
    public function testAnEmptyValueStillUnassigns(string $engine): void
    {
        self::assertNull($this->assigneeAfter($engine, '', self::AGENT));
    }

    #[DataProvider('engines')]
    public function testAUlidKeyIsCheckedLikeAnyOther(string $engine): void
    {
        $agent = '01JABCDEFGHJKMNPQRSTVWXYZ0';
        $previous = $_ENV['ESCALATED_USER_KEY_TYPE'] ?? null;
        $_ENV['ESCALATED_USER_KEY_TYPE'] = 'uuid';
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            self::createSchema();
            self::entityManager()->persist((new AgentProfile())->setUserId($agent));
            self::entityManager()->flush();

            self::assertSame($agent, $this->assigneeAfter($engine, $agent));
            self::assertSame($agent, $this->assigneeAfter($engine, '01JABCDEFGHJKMNPQRSTVWXYZ1', $agent, 'ESC-2'));
        } finally {
            unset($_ENV['ESCALATED_USER_KEY_TYPE']);
            if (null !== $previous) {
                $_ENV['ESCALATED_USER_KEY_TYPE'] = $previous;
            }
        }
    }

    public function testTheWorkflowLogSaysTheAssignmentFailed(): void
    {
        $this->assigneeAfter('workflow', (string) self::CUSTOMER);

        $log = self::entityManager()->getRepository(WorkflowLog::class)->findOneBy([]);
        self::assertNotNull($log);
        self::assertStringContainsString('failed', (string) json_encode($log->getActionsExecuted()));
        self::assertSame('failed', $log->toArray()['status']);
        self::assertSame($log->getActionsExecuted()[0]['error'], $log->toArray()['error_message']);
    }

    public function testTheWorkflowLogSaysTheDelayedAssignmentFailed(): void
    {
        $em = self::entityManager();
        $ticket = (new Ticket())->setSubject('Printer on fire')->setReference('ESC-1');
        $workflow = (new Workflow())->setName('Assign later')->setTriggerEvent('ticket.created')->setConditions([])->setActions([])->setIsActive(true);
        $em->persist($ticket);
        $em->persist($workflow);
        $em->flush();
        $em->persist((new DelayedAction())
            ->setWorkflowId((int) $workflow->getId())
            ->setTicketId((int) $ticket->getId())
            ->setActionData(['type' => 'assign_agent', 'value' => (string) self::CUSTOMER])
            ->setExecuteAt(new \DateTimeImmutable('-1 minute')));
        $em->flush();

        self::getContainer()->get(WorkflowEngine::class)->processDelayedActions();

        $log = $em->getRepository(WorkflowLog::class)->findOneBy([], ['id' => 'DESC']);
        self::assertSame('ticket.created', $log?->getTriggerEvent());
        self::assertSame('failed', $log->getActionsExecuted()[0]['status']);
        self::assertNotEmpty($log->getActionsExecuted()[0]['error']);
        self::assertSame('failed', $log->toArray()['status']);
        self::assertSame($log->getActionsExecuted()[0]['error'], $log->toArray()['error_message']);
    }

    public function testADelayedActionIsLoggedUnderTheEventThatScheduledIt(): void
    {
        $em = self::entityManager();
        $ticket = (new Ticket())->setSubject('Printer on fire')->setReference('ESC-1');
        $workflow = (new Workflow())->setName('Assign later')->setTriggerEvent('ticket.created')->setConditions([])
            ->setActions([['type' => 'delay', 'value' => 0], ['type' => 'assign_agent', 'value' => (string) self::AGENT]])->setIsActive(true);
        $em->persist($workflow);
        $em->flush();
        // Saving the ticket runs the workflow.
        $em->persist($ticket);
        $em->flush();
        $workflow->setTriggerEvent('reply.created');
        $em->flush();

        self::getContainer()->get(WorkflowEngine::class)->processDelayedActions();

        self::assertSame(self::AGENT, $ticket->getAssignedTo());
        $logs = $em->getRepository(WorkflowLog::class)->findBy([], ['id' => 'ASC']);
        self::assertCount(2, $logs);
        self::assertSame('ticket.created', $logs[1]->getTriggerEvent());
        self::assertSame('success', $logs[1]->toArray()['status']);
    }

    private function assigneeAfter(string $engine, string $value, int|string|null $before = null, string $reference = 'ESC-1'): int|string|null
    {
        $em = self::entityManager();
        $ticket = (new Ticket())->setSubject('Printer on fire')->setDescription('Help')->setReference($reference);
        $ticket->setStatus(Ticket::STATUS_OPEN);
        $ticket->setAssignedTo($before);
        $em->persist($ticket);

        $container = self::getContainer();
        if ('automation' === $engine) {
            $em->persist((new Automation())->setName('Assign')->setConditions([])->setActions([['type' => 'assign', 'value' => $value]]));
            $em->flush();
            $container->get(AutomationRunner::class)->run();
        } elseif ('escalation' === $engine) {
            $em->persist((new EscalationRule())->setName('Assign')->setConditions([])->setActions([['type' => 'assign_to', 'value' => $value]])->setSortOrder(0)->setIsActive(true));
            $em->flush();
            $container->get(EscalationService::class)->evaluateRules();
        } else {
            $em->persist((new Workflow())->setName('Assign')->setTriggerEvent('ticket.created')->setConditions([])->setActions([['type' => 'assign_agent', 'value' => $value]])->setIsActive(true));
            $em->flush();
            $container->get(WorkflowEngine::class)->processEvent('ticket.created', $ticket);
        }

        $em->clear();
        $stored = $em->getRepository(Ticket::class)->findOneBy(['reference' => $reference]);
        self::assertNotNull($stored);

        return $stored->getAssignedTo();
    }
}
