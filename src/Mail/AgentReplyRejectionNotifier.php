<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail;

use Escalated\Symfony\Entity\Ticket;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Tells a staff member that their emailed reply did not post, and why, as
 * escalated-laravel's AgentEmailReplyRejectedNotification.
 *
 * Sent only to the address stored on their account, never to the From
 * address of the rejected message, at most {@see NOTICES_PER_HOUR} an hour
 * per person (counted in the guest rate limit's cache pool). It is marked
 * `Auto-Submitted: auto-generated` so an out-of-office responder does not
 * answer it, and carries no signed Reply-To, so replying to it cannot post on
 * a ticket.
 */
class AgentReplyRejectionNotifier
{
    /** Rejection notices one staff member can receive per hour. */
    public const NOTICES_PER_HOUR = 3;

    /** Why the reply did not post, completing "did not post: ...". */
    public const REASONS = [
        'sender_mismatch' => 'it was sent from an address that does not match your account.',
        'not_authenticated' => 'your mail server did not prove the message came from your domain (DMARC, or SPF and DKIM, did not pass).',
        'authentication_not_configured' => 'sender checks for replies by email are not set up yet. An administrator needs to finish the setup under Settings > Replies by Email.',
        'domain_not_allowed' => 'replies by email are not accepted from your email domain.',
        'no_access' => 'you no longer have access to this ticket.',
        'ticket_not_found' => 'the ticket no longer exists.',
        'empty_body' => 'no new text was found above the quoted message.',
    ];

    private LoggerInterface $logger;

    public function __construct(
        private readonly ?MailerInterface $mailer = null,
        #[Autowire(service: 'escalated.agent_replies.notice_limiter')]
        private readonly ?RateLimiterFactory $limiter = null,
        private readonly ?UrlGeneratorInterface $urls = null,
        #[Autowire('%escalated.notifications.from_address%')]
        private readonly ?string $fromAddress = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Send the notice unless this person has had their hourly share.
     *
     * @return bool whether a notice was sent
     */
    public function notify(string $email, int|string $userId, string $reason, ?Ticket $ticket, ?int $ticketId = null): bool
    {
        if (null === $this->mailer) {
            return false;
        }

        if (null !== $this->limiter
            && !$this->limiter->create('agent_reply_rejected_'.hash('sha256', (string) $userId))->consume()->isAccepted()) {
            $this->logger->info('[Escalated] Agent email reply rejection notice rate-limited.', ['user_id' => $userId, 'reason' => $reason]);

            return false;
        }

        $this->mailer->send($this->build($email, $reason, $ticket, $ticketId));

        return true;
    }

    public function build(string $email, string $reason, ?Ticket $ticket, ?int $ticketId = null): Email
    {
        $reference = $ticket?->getReference() ?? '#'.($ticketId ?? '?');
        $url = null !== $ticket && 'no_access' !== $reason ? $this->ticketUrl($ticket) : null;
        $why = self::REASONS[$reason] ?? 'it could not be accepted.';

        $text = sprintf("Your emailed reply to ticket %s did not post: %s\n\nOpen the ticket to reply there instead.", $reference, $why);
        if (null !== $url) {
            $text .= "\n\nView Ticket: ".$url;
        }

        $email = (new Email())
            ->to($email)
            ->subject(sprintf('Your reply to %s did not post', $reference))
            ->text($text);
        if (null !== $this->fromAddress && '' !== $this->fromAddress) {
            $email->from($this->fromAddress);
        }
        $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');

        return $email;
    }

    private function ticketUrl(Ticket $ticket): ?string
    {
        if (null === $this->urls || null === $ticket->getReference()) {
            return null;
        }

        try {
            return $this->urls->generate('escalated.agent.tickets.show', ['reference' => $ticket->getReference()], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            return null;
        }
    }
}
