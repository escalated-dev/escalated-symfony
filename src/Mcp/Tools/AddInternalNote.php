<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp\Tools;

use Escalated\Symfony\Mcp\McpTicketPresenter;
use Escalated\Symfony\Mcp\McpTool;
use Escalated\Symfony\Service\TicketService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\User\UserInterface;

/** An internal note, as the agent, through the same service as the agent UI. */
class AddInternalNote extends McpTool
{
    public function __construct(
        private readonly TicketService $tickets,
        private readonly McpTicketPresenter $presenter,
        #[Autowire(param: 'escalated.user_class')]
        private readonly string $userClass,
    ) {
    }

    public function name(): string
    {
        return 'add_internal_note';
    }

    public function title(): string
    {
        return 'Add an internal note';
    }

    public function description(): string
    {
        return 'Add an internal note to a ticket, as you. Internal notes are seen by agents only, never by the customer. Use this for summaries, findings and draft replies for a person to review.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'body' => ['type' => 'string', 'description' => 'The note text (plain text).'],
        ];
    }

    protected function required(): array
    {
        return ['reference', 'body'];
    }

    protected function maxLengths(): array
    {
        return ['body' => 65535];
    }

    public function annotations(): array
    {
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false];
    }

    public function permissionsFor(array $arguments): array
    {
        return ['reply.create_internal'];
    }

    public function handle(array $arguments, UserInterface $user, int|string $userKey): array
    {
        $ticket = $this->findTicket($arguments['reference']);
        $this->authorize('ESCALATED_TICKET_REPLY', $ticket, "You may not add notes to ticket {$ticket->getReference()}.");

        $note = $this->tickets->addReply($ticket, $userKey, $arguments['body'], true, $this->userClass, ['source' => 'mcp']);

        return [
            'reference' => $ticket->getReference(),
            'note' => $this->presenter->message($ticket, $note),
            'message' => "Internal note added to {$ticket->getReference()}.",
        ];
    }
}
