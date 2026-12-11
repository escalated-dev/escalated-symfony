<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail;

use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Twig\Environment;

/**
 * Builds and sends one ticket notification email to one recipient, as
 * escalated-laravel's NewTicketNotification, TicketReplyNotification,
 * TicketAssignedNotification and TicketStatusChangedNotification do.
 *
 * Each message is threaded into the ticket's conversation by
 * {@see ThreadingHeadersService}: the new-ticket message is the thread's root,
 * a reply carries its own Message-ID, and every message carries the signed
 * Reply-To. All but replies written by a person are marked
 * `Auto-Submitted: auto-generated`.
 *
 * While agent replies by email (or requester quote stripping) are on, every
 * message starts with the marker line `##- Reply above this line -##`, and a
 * staff member's copy that carries their own Reply-To says they can answer
 * by email or start with #note for an internal note.
 *
 * The HTML and text bodies are the Twig templates
 * `@Escalated/email/ticket_notification.html.twig` and `.txt.twig`; a host
 * overrides them the usual way (templates/bundles/EscalatedBundle/email/).
 */
class TicketNotificationMailer
{
    public const NEW_TICKET = 'new_ticket';
    public const REPLY = 'reply';
    public const ASSIGNED = 'assigned';
    public const STATUS_CHANGED = 'status_changed';

    public const KINDS = [self::NEW_TICKET, self::REPLY, self::ASSIGNED, self::STATUS_CHANGED];

    /** Reply metadata keys that mark a reply a workflow or the system wrote. */
    private const SYSTEM_MARKERS = ['workflow_id', 'automation_id', 'system_note'];

    public function __construct(
        private readonly ThreadingHeadersService $threading,
        private readonly Environment $twig,
        private readonly BrandingSettings $branding,
        private readonly ?MailerInterface $mailer = null,
        #[Autowire('%escalated.notifications.from_address%')]
        private readonly ?string $fromAddress = null,
    ) {
    }

    public function canSend(): bool
    {
        return null !== $this->mailer;
    }

    /**
     * @param array{from?: ?string, to?: string} $status the status labels, for a status change
     */
    public function send(
        string $kind,
        Ticket $ticket,
        TicketMailRecipient $recipient,
        ?string $url = null,
        ?Reply $reply = null,
        ?string $authorName = null,
        bool $fromCustomer = false,
        array $status = [],
    ): ?Email {
        if (null === $this->mailer) {
            return null;
        }

        $email = $this->build($kind, $ticket, $recipient, $url, $reply, $authorName, $fromCustomer, $status);
        $this->mailer->send($email);

        return $email;
    }

    /**
     * @param array{from?: ?string, to?: string} $status
     */
    public function build(
        string $kind,
        Ticket $ticket,
        TicketMailRecipient $recipient,
        ?string $url = null,
        ?Reply $reply = null,
        ?string $authorName = null,
        bool $fromCustomer = false,
        array $status = [],
    ): Email {
        if (!\in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown ticket notification "%s".', $kind));
        }

        $context = [
            'kind' => $kind,
            'ticket' => [
                'reference' => $ticket->getReference(),
                'subject' => $ticket->getSubject(),
                'priority' => ucfirst($ticket->getPriority()),
                'description' => self::plainText((string) $ticket->getDescription()),
            ],
            'recipient' => ['name' => $recipient->name, 'is_agent' => $recipient->isAgent],
            'intro' => $this->intro($kind, $recipient, $fromCustomer, $authorName),
            'message' => match ($kind) {
                self::NEW_TICKET => self::plainText((string) $ticket->getDescription()),
                self::REPLY => self::plainText(null !== $reply ? $reply->getBody() : ''),
                default => '',
            },
            'status' => ['from' => $status['from'] ?? null, 'to' => $status['to'] ?? null],
            'url' => $url,
            'branding' => $this->branding->toArray(),
            // Agent replies by email: the line quoted history is cut at, and
            // for a staff copy with their own Reply-To, how to answer.
            'reply_marker' => $this->threading->replyMarkerEnabled() ? QuotedReply::markerLine() : null,
            'agent_reply_hint' => $this->threading->usesAgentReplyAddress($ticket, $recipient),
        ];

        $email = (new Email())
            ->to(null !== $recipient->name ? new Address($recipient->email, $recipient->name) : $recipient->email)
            ->subject($this->subject($kind, $ticket, $status))
            ->text($this->twig->render('@Escalated/email/ticket_notification.txt.twig', $context))
            ->html($this->twig->render('@Escalated/email/ticket_notification.html.twig', $context));
        if (null !== $this->fromAddress && '' !== $this->fromAddress) {
            $email->from($this->fromAddress);
        }

        if (self::NEW_TICKET === $kind) {
            $this->threading->applyAnchor($email, $ticket, $recipient);
        } else {
            $this->threading->applyThread(
                $email,
                $ticket,
                self::REPLY === $kind ? $reply?->getId() : null,
                $recipient,
                self::REPLY !== $kind || (null !== $reply && self::isSystemReply($reply)),
            );
        }

        return $email;
    }

    /**
     * The subject lines of escalated-laravel's notifications. Each carries
     * the ticket reference.
     *
     * @param array{from?: ?string, to?: string} $status
     */
    private function subject(string $kind, Ticket $ticket, array $status): string
    {
        $reference = $ticket->getReference();

        return match ($kind) {
            self::NEW_TICKET => sprintf('[%s] New Ticket: %s', $reference, $ticket->getSubject()),
            self::REPLY => sprintf('Re: [%s] %s', $reference, $ticket->getSubject()),
            self::ASSIGNED => sprintf('[%s] Ticket Assigned to You', $reference),
            default => sprintf('[%s] Status Updated: %s', $reference, $status['to'] ?? 'Updated'),
        };
    }

    private function intro(string $kind, TicketMailRecipient $recipient, bool $fromCustomer, ?string $authorName): string
    {
        return match ($kind) {
            self::NEW_TICKET => $recipient->isAgent
                ? 'A new support ticket has been created.'
                : 'We have received your request and will get back to you soon.',
            self::REPLY => match (true) {
                $recipient->isAgent && $fromCustomer => 'The customer replied to the ticket.',
                $recipient->isAgent => null !== $authorName ? sprintf('%s replied to the ticket.', $authorName) : 'A new reply was added to the ticket.',
                default => 'A new reply has been added to your ticket.',
            },
            self::ASSIGNED => 'A ticket has been assigned to you.',
            default => $recipient->isAgent
                ? 'The status of this ticket has been updated.'
                : 'The status of your ticket has been updated.',
        };
    }

    /**
     * A reply a workflow, an automation or the system wrote: no author and a
     * system marker. Replies by agents, customers and guests are a person's
     * words and are not marked auto-generated.
     */
    private static function isSystemReply(Reply $reply): bool
    {
        $authorId = $reply->getAuthorId();
        if (null !== $authorId && '' !== (string) $authorId) {
            return false;
        }

        return [] !== array_intersect_key($reply->getMetadata() ?? [], array_flip(self::SYSTEM_MARKERS));
    }

    /**
     * Reply and ticket bodies may be HTML from the editor or an email. Mail
     * shows them as text (Twig escapes it), so no markup from a message is
     * ever rendered.
     */
    public static function plainText(string $html): string
    {
        $text = preg_replace('#<br\s*/?>|</(p|div|li|h[1-6]|blockquote|tr)>#i', "\n", $html) ?? $html;
        $text = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
