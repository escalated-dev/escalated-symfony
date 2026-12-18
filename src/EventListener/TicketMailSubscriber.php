<?php

declare(strict_types=1);

namespace Escalated\Symfony\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Events;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketFollower;
use Escalated\Symfony\Entity\TicketStatus;
use Escalated\Symfony\Event\TicketWorkflowEvent;
use Escalated\Symfony\Import\ImportContext;
use Escalated\Symfony\Mail\TicketMailRecipient;
use Escalated\Symfony\Mail\TicketMailRecipients;
use Escalated\Symfony\Mail\TicketMailSettings;
use Escalated\Symfony\Mail\TicketNotificationMailer;
use Escalated\Symfony\Rendering\UserDirectory;
use Escalated\Symfony\Repository\TicketStatusRepository;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Service\AgentPanel;
use Escalated\Symfony\Widget\WidgetSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Ticket notification email, as escalated-laravel's SendNewTicketNotifications,
 * SendReplyNotifications, SendAssignmentNotification and
 * SendStatusChangeNotification listeners:
 *
 *  - new ticket: the requester, and the assignee when the ticket starts assigned;
 *  - public reply: the assignee and the followers, and for a reply an agent
 *    (or the system) wrote, the requester;
 *  - assigned: the newly assigned agent;
 *  - status changed (resolved included): the requester and the followers.
 *
 * Mail to agents is behind `notify_agents_by_email` and mail to the requester
 * behind `notify_requesters_by_email` ({@see TicketMailSettings}); both are
 * off by default. Every recipient gets their own message. Nobody is mailed
 * about their own action and nothing is sent while an import runs. Internal
 * notes are emailed to nobody: as in escalated-laravel, a note raises
 * `note.created` for webhooks, plugins and workflows only.
 *
 * Events are collected while the request runs and the mail is sent on
 * terminate (HTTP and console), as webhooks and plugin events are: the ticket
 * has its reference by then, and a mail failure is logged and never fails the
 * change that caused it.
 */
#[AsDoctrineListener(event: Events::postPersist)]
class TicketMailSubscriber implements EventSubscriberInterface
{
    /** @var list<array{0: string, 1: Ticket, 2: array<string, mixed>}> */
    private array $pending = [];

    public function __construct(
        private readonly TicketNotificationMailer $mailer,
        private readonly TicketMailRecipients $recipients,
        private readonly TicketMailSettings $settings,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly ?AgentPanel $panel = null,
        private readonly ?UserDirectory $users = null,
        private readonly ?UrlGeneratorInterface $urls = null,
        private readonly ?WidgetSettings $widget = null,
        private readonly ?TicketAccess $access = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            TicketWorkflowEvent::class => 'onTicketEvent',
            KernelEvents::TERMINATE => ['flush', -8],
            ConsoleEvents::TERMINATE => ['flush', -8],
        ];
    }

    public function postPersist(PostPersistEventArgs $args): void
    {
        $entity = $args->getObject();
        if ($entity instanceof Ticket && !ImportContext::isImporting() && !$entity->isChatActive()) {
            $this->pending[] = ['ticket.created', $entity, []];
        }
    }

    public function onTicketEvent(TicketWorkflowEvent $event): void
    {
        if (ImportContext::isImporting()) {
            return;
        }
        // The chat may end before the pending mail is flushed.
        if ('reply.created' === $event->triggerName && $event->ticket->isChatActive()) {
            return;
        }
        if (\in_array($event->triggerName, ['reply.created', 'ticket.assigned', 'ticket.status_changed'], true)) {
            $this->pending[] = [$event->triggerName, $event->ticket, $event->context];
        }
    }

    /**
     * Sends what was collected. Called on terminate; safe to call again.
     */
    public function flush(): void
    {
        if ([] === $this->pending) {
            return;
        }
        $pending = $this->pending;
        $this->pending = [];

        if (!$this->mailer->canSend()) {
            return;
        }

        try {
            $agents = $this->settings->agents();
            $requesters = $this->settings->requesters();
        } catch (\Throwable $e) {
            $this->logger->warning('[Escalated] ticket notification email skipped: '.$e->getMessage());

            return;
        }
        if (!$agents && !$requesters) {
            return;
        }

        foreach ($pending as [$name, $ticket, $context]) {
            try {
                match ($name) {
                    'ticket.created' => $this->ticketCreated($ticket, $agents, $requesters),
                    'reply.created' => $this->replyCreated($ticket, $context, $agents, $requesters),
                    'ticket.assigned' => $this->ticketAssigned($ticket, $context, $agents),
                    'ticket.status_changed' => $this->statusChanged($ticket, $context, $agents, $requesters),
                    default => null,
                };
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf('[Escalated] %s notification email for ticket #%s failed: %s', $name, $ticket->getId() ?? '?', $e->getMessage()));
            }
        }
    }

    private function ticketCreated(Ticket $ticket, bool $agents, bool $requesters): void
    {
        $to = [];
        if ($requesters) {
            $to[] = $this->recipients->requester($ticket);
        }
        // The assignee when there is one by now (a workflow may have assigned
        // the new ticket), unless they filed it themselves.
        $assignee = $ticket->getAssignedTo();
        if ($agents && !TicketMailRecipients::sameUser($assignee, $ticket->getRequesterId())) {
            array_push($to, ...$this->staff($ticket, [$assignee]));
        }

        $this->deliver(TicketNotificationMailer::NEW_TICKET, $ticket, $to);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function replyCreated(Ticket $ticket, array $context, bool $agents, bool $requesters): void
    {
        $id = $context['reply_id'] ?? null;
        $reply = null !== $id ? $this->em->find(Reply::class, $id) : null;
        // Only public replies are mailed; an internal note emails nobody.
        if (!$reply instanceof Reply || 'reply' !== $reply->getType() || $reply->isInternalNote()) {
            return;
        }
        $author = $reply->getAuthorId();
        $requesterId = $ticket->getRequesterId();
        $fromCustomer = $this->isCustomerSide($reply);

        $to = [];
        if ($requesters && !$fromCustomer && !TicketMailRecipients::sameUser($author, $requesterId)) {
            $to[] = $this->recipients->requester($ticket);
        }
        if ($agents) {
            $assignee = $ticket->getAssignedTo();
            $staff = [];
            if (!TicketMailRecipients::sameUser($author, $assignee)) {
                $staff[] = $assignee;
            }
            foreach ($this->followers($ticket) as $follower) {
                if (!TicketMailRecipients::sameUser($follower, $author)
                    && !TicketMailRecipients::sameUser($follower, $requesterId)
                    && !TicketMailRecipients::sameUser($follower, $assignee)) {
                    $staff[] = $follower;
                }
            }
            array_push($to, ...$this->staff($ticket, $staff));
        }

        $authorName = $fromCustomer || !TicketMailRecipients::isUser($author) ? null : $this->users?->name($author);
        $this->deliver(TicketNotificationMailer::REPLY, $ticket, $to, $reply, $authorName, $fromCustomer);
    }

    /**
     * @param array<string, mixed> $context
     */
    private function ticketAssigned(Ticket $ticket, array $context, bool $agents): void
    {
        $agentId = $context['agent_id'] ?? null;
        // Assigning a ticket to yourself tells you nothing.
        if (!$agents || TicketMailRecipients::sameUser($context['causer_id'] ?? null, $agentId)) {
            return;
        }

        $this->deliver(TicketNotificationMailer::ASSIGNED, $ticket, $this->staff($ticket, [$agentId]));
    }

    /**
     * @param array<string, mixed> $context
     */
    private function statusChanged(Ticket $ticket, array $context, bool $agents, bool $requesters): void
    {
        $causer = $context['causer_id'] ?? null;
        $to = [];
        if ($requesters) {
            $requester = $this->recipients->requester($ticket);
            if (null !== $requester && !TicketMailRecipients::sameUser($causer, $requester->userId)) {
                $to[] = $requester;
            }
        }
        if ($agents) {
            $followers = array_filter(
                $this->followers($ticket),
                static fn (int|string $follower): bool => !TicketMailRecipients::sameUser($follower, $ticket->getRequesterId())
                    && !TicketMailRecipients::sameUser($follower, $causer),
            );
            array_push($to, ...$this->staff($ticket, $followers));
        }

        $this->deliver(TicketNotificationMailer::STATUS_CHANGED, $ticket, $to, status: [
            'from' => $this->statusLabel($context['old_status'] ?? null, $context['old_custom_status'] ?? null),
            'to' => $this->statusLabel($context['new_status'] ?? null, $context['new_custom_status'] ?? null) ?? 'Updated',
        ]);
    }

    /**
     * One message per recipient; an address is mailed once per event.
     *
     * @param list<TicketMailRecipient|null>     $to
     * @param array{from?: ?string, to?: string} $status
     */
    private function deliver(
        string $kind,
        Ticket $ticket,
        array $to,
        ?Reply $reply = null,
        ?string $authorName = null,
        bool $fromCustomer = false,
        array $status = [],
    ): void {
        $seen = [];
        foreach ($to as $recipient) {
            if (null === $recipient) {
                continue;
            }
            $address = strtolower($recipient->email);
            if (isset($seen[$address])) {
                continue;
            }
            $seen[$address] = true;

            try {
                $this->mailer->send($kind, $ticket, $recipient, $this->ticketUrl($ticket, $recipient), $reply, $authorName, $fromCustomer, $status);
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf('[Escalated] %s email to a recipient of ticket #%s failed: %s', $kind, $ticket->getId() ?? '?', $e->getMessage()));
            }
        }
    }

    /**
     * The agent ticket page for staff, the customer ticket page for a
     * requester user, and for a guest the guest portal page where they prove
     * their email (a guest grant is never put in mail). Null when the route
     * is not registered (UI or guest routes off).
     */
    private function ticketUrl(Ticket $ticket, TicketMailRecipient $recipient): ?string
    {
        if (null === $this->urls) {
            return null;
        }

        try {
            if ($recipient->isAgent) {
                return $this->urls->generate('escalated.agent.tickets.show', ['reference' => $ticket->getReference()], UrlGeneratorInterface::ABSOLUTE_URL);
            }
            if (null !== $recipient->userId) {
                return $this->urls->generate('escalated.customer.tickets.show', ['reference' => $ticket->getReference()], UrlGeneratorInterface::ABSOLUTE_URL);
            }
            if (null !== $this->widget && !$this->widget->isAllowGuestTickets()) {
                return null;
            }

            return $this->urls->generate('escalated.guest.tickets.create', [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Staff recipients who can see the ticket. With department visibility or
     * account scoping, someone who has left the ticket's department (or is no
     * longer staff) is not mailed about it, as mentions and broadcasts are
     * filtered ({@see TicketAccess::canReceive()}).
     *
     * @param iterable<int|string|null> $ids
     *
     * @return list<TicketMailRecipient>
     */
    private function staff(Ticket $ticket, iterable $ids): array
    {
        $allowed = [];
        foreach ($ids as $id) {
            if (TicketMailRecipients::isUser($id) && (null === $this->access || $this->access->canReceive($ticket, $id))) {
                $allowed[] = $id;
            }
        }

        return $this->recipients->agents($allowed);
    }

    /**
     * @return list<int|string>
     */
    private function followers(Ticket $ticket): array
    {
        $ids = [];
        foreach ($this->em->getRepository(TicketFollower::class)->findBy(['ticketId' => $ticket->getId()]) as $follower) {
            $ids[] = $follower->getUserId();
        }

        return $ids;
    }

    private function isCustomerSide(Reply $reply): bool
    {
        if (null !== $this->panel) {
            return $this->panel->isCustomerSide($reply);
        }
        $author = $reply->getAuthorId();

        return !$reply->isInternalNote()
            && (!TicketMailRecipients::isUser($author) || TicketMailRecipients::sameUser($author, $reply->getTicket()->getRequesterId()));
    }

    private function statusLabel(mixed $status, mixed $customSlug): ?string
    {
        if (\is_string($customSlug) && '' !== $customSlug) {
            $repository = $this->em->getRepository(TicketStatus::class);
            $custom = $repository instanceof TicketStatusRepository ? $repository->findCustomBySlug($customSlug) : null;
            if (null !== $custom) {
                return $custom->getLabel();
            }
        }
        if (!\is_string($status) || '' === $status) {
            return null;
        }

        return Ticket::STATUS_LIVE === $status ? 'Live chat' : ucwords(str_replace('_', ' ', $status));
    }
}
