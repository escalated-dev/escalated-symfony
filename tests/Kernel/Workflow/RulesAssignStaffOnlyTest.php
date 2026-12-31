<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Workflow;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Automation;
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

    public function testTheWorkflowLogSaysTheAssignmentFailed(): void
    {
        $this->assigneeAfter('workflow', (string) self::CUSTOMER);

        $log = self::entityManager()->getRepository(WorkflowLog::class)->findOneBy([]);
        self::assertNotNull($log);
        self::assertStringContainsString('failed', (string) json_encode($log->getActionsExecuted()));
    }

    private function assigneeAfter(string $engine, string $value, ?int $before = null): int|string|null
    {
        $em = self::entityManager();
        $ticket = (new Ticket())->setSubject('Printer on fire')->setDescription('Help')->setReference('ESC-1');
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
        $stored = $em->getRepository(Ticket::class)->findOneBy(['reference' => 'ESC-1']);
        self::assertNotNull($stored);

        return $stored->getAssignedTo();
    }
}
