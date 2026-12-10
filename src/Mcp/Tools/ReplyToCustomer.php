<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp\Tools;

use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Mcp\McpTicketPresenter;
use Escalated\Symfony\Mcp\McpTool;
use Escalated\Symfony\Service\TicketService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * A public reply the customer receives, as the agent. Off unless the admin
 * turns on mcp_allow_customer_replies.
 */
class ReplyToCustomer extends McpTool
{
    public function __construct(
        private readonly TicketService $tickets,
        private readonly McpTicketPresenter $presenter,
        private readonly McpSettings $settings,
        #[Autowire(param: 'escalated.user_class')]
        private readonly string $userClass,
    ) {
    }

    public function name(): string
    {
        return 'reply_to_customer';
    }

    public function title(): string
    {
        return 'Reply to the customer';
    }

    public function description(): string
    {
        return 'Send a public reply on a ticket, as you. The customer receives it (usually by email), so only send text you have confirmed with the person you are helping.';
    }

    protected function properties(): array
    {
        return [
            'reference' => ['type' => 'string', 'description' => 'The ticket reference, e.g. ESC-1042, or its numeric id.'],
            'body' => ['type' => 'string', 'description' => 'The reply text the customer will receive (plain text).'],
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
        return ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => true];
    }

    public function enabled(): bool
    {
        return $this->settings->allowCustomerReplies();
    }

    public function disabledMessage(): string
    {
        return 'Replying to customers from an AI assistant is turned off by your Escalated admin. Use add_internal_note to leave the reply as an internal note, and a person can send it from the ticket page.';
    }

    public function permissionsFor(array $arguments): array
    {
        return ['reply.create'];
    }

    public function handle(array $arguments, UserInterface $user, int|string $userKey): array
    {
        $ticket = $this->findTicket($arguments['reference']);
        $this->authorize('ESCALATED_TICKET_REPLY', $ticket, "You may not reply on ticket {$ticket->getReference()}.");

        $reply = $this->tickets->addReply($ticket, $userKey, $arguments['body'], false, $this->userClass, ['source' => 'mcp']);

        return [
            'reference' => $ticket->getReference(),
            'reply' => $this->presenter->message($ticket, $reply),
            'message' => "Reply sent on {$ticket->getReference()}.",
        ];
    }
}
