<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp\Tools;

use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Mcp\McpTicketPresenter;
use Escalated\Symfony\Mcp\McpTool;
use Escalated\Symfony\Mcp\ToolException;
use Escalated\Symfony\Security\RoutePermissions;
use Escalated\Symfony\Service\AssignmentService;
use Escalated\Symfony\Service\TicketService;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Status, priority and "assign to me", through the same services as the agent
 * UI. Off when the admin turns off mcp_allow_ticket_updates.
 */
class UpdateTicket extends McpTool
{
    public const PRIORITIES = [Ticket::PRIORITY_LOW, Ticket::PRIORITY_MEDIUM, Ticket::PRIORITY_HIGH, Ticket::PRIORITY_URGENT, Ticket::PRIORITY_CRITICAL];

    public function __construct(
        private readonly TicketService $tickets,
        private readonly AssignmentService $assignments,
        private readonly McpTicketPresenter $presenter,
        private readonly McpSettings $settings,
    ) {
    }

    public function name(): string
    {
        return 'update_ticket';
    }

    public function title(): string
    {
        return 'Update a ticket';
    }

    public function description(): string
    {
        return 'Change a ticket\'s status or priority, or assign it to yourself. Give at least one of status, priority or assign_to_me.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'status' => ['type' => 'string', 'enum' => self::statuses(), 'description' => 'The new status.'],
            'priority' => ['type' => 'string', 'enum' => self::PRIORITIES, 'description' => 'The new priority.'],
            'assign_to_me' => ['type' => 'boolean', 'description' => 'true assigns the ticket to you.'],
        ];
    }

    protected function required(): array
    {
        return ['reference'];
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    }

    public function enabled(): bool
    {
        return $this->settings->allowTicketUpdates();
    }

    public function disabledMessage(): string
    {
        return 'Changing tickets from an AI assistant is turned off by your Escalated admin. Use add_internal_note to suggest the change, and a person can make it from the ticket page.';
    }

    public function permissionsFor(array $arguments): array
    {
        $required = [];
        if (isset($arguments['status']) || isset($arguments['priority'])) {
            $required[] = 'ticket.edit';
        }
        if (isset($arguments['status']) && \in_array($arguments['status'], RoutePermissions::CLOSING_STATUSES, true)) {
            $required[] = 'ticket.close';
        }
        if (!empty($arguments['assign_to_me'])) {
            $required[] = 'ticket.assign';
        }

        return $required;
    }

    /** Listed to an agent who may change tickets or take them. */
    public function visibleWith(array $granted): bool
    {
        return \in_array('ticket.edit', $granted, true) || \in_array('ticket.assign', $granted, true);
    }

    public function handle(array $arguments, UserInterface $user, int|string $userKey): array
    {
        $status = $arguments['status'] ?? null;
        $priority = $arguments['priority'] ?? null;
        $assign = !empty($arguments['assign_to_me']);

        if (null === $status && null === $priority && !$assign) {
            throw new ToolException('Nothing to change: give status, priority or assign_to_me.');
        }

        $ticket = $this->findTicket($arguments['reference']);
        $reference = $ticket->getReference();
        if (null !== $status || null !== $priority) {
            $this->authorize('ESCALATED_TICKET_UPDATE', $ticket, "You may not change ticket {$reference}.");
        }
        if ($assign) {
            $this->authorize('ESCALATED_TICKET_ASSIGN', $ticket, "You may not assign ticket {$reference}.");
        }

        // Checked up front, as the staff API does, so nothing changes when
        // the status move is refused.
        if (null !== $status && $ticket->getStatus() !== $status && !$ticket->canTransitionTo($status)) {
            throw new ToolException("Cannot change the status of {$reference} from {$ticket->getStatus()} to {$status}.");
        }

        $changes = [];
        if (null !== $status && $ticket->getStatus() !== $status) {
            $ticket = $this->tickets->changeStatus($ticket, $status, $userKey);
            $changes[] = "status set to {$status}";
        }
        if (null !== $priority && $ticket->getPriority() !== $priority) {
            $ticket = $this->tickets->changePriority($ticket, $priority, $userKey);
            $changes[] = "priority set to {$priority}";
        }
        if ($assign && (string) $ticket->getAssignedTo() !== (string) $userKey) {
            try {
                $ticket = $this->assignments->assign($ticket, $userKey, $userKey);
            } catch (\InvalidArgumentException $e) {
                throw new ToolException($e->getMessage());
            }
            $changes[] = 'assigned to you';
        }

        return [
            'ticket' => $this->presenter->summary($ticket),
            'changes' => $changes,
            'message' => [] === $changes
                ? "{$reference} already had those values; nothing changed."
                : "{$reference}: ".implode(', ', $changes).'.',
        ];
    }

    /**
     * Every built-in status except live, which only a chat sets.
     *
     * @return list<string>
     */
    public static function statuses(): array
    {
        return array_values(array_diff(ListTickets::STATUSES, [Ticket::STATUS_LIVE]));
    }
}
