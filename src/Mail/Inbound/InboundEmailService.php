<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Escalated\Symfony\Entity\InboundReceipt;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Mail\AgentReplyRejectionNotifier;
use Escalated\Symfony\Mail\HtmlSanitizer;
use Escalated\Symfony\Mail\InboundEmailSettings;
use Escalated\Symfony\Mail\MessageIdUtil;
use Escalated\Symfony\Mail\QuotedReply;
use Escalated\Symfony\Mail\SenderAuthentication;
use Escalated\Symfony\Service\TicketService;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Orchestrates the full inbound email pipeline:
 *
 *     parser output → router resolution → reply-on-existing or
 *     create-new-ticket
 *
 * Called from {@see \Escalated\Symfony\Controller\InboundEmailController}
 * after the parser normalizes the provider payload. Mirrors the
 * NestJS reference InboundRouterService and the .NET / Spring / Go /
 * Phoenix ports.
 *
 * A message sent to a staff member's own Reply-To (agent reply by email,
 * off by default; docs/agent-email-replies.md) is handled before any of
 * that: it posts on the ticket as that staff member or is rejected, and never
 * opens a ticket.
 *
 * Attachment persistence is scoped out: provider-hosted attachments
 * (Mailgun) carry their downloadUrl through to
 * {@see ProcessResult::$pendingAttachmentDownloads} so a follow-up
 * worker can fetch + persist out-of-band.
 */
class InboundEmailService
{
    public const OUTCOME_REPLIED_TO_EXISTING = 'replied_to_existing';
    public const OUTCOME_CREATED_NEW = 'created_new';
    public const OUTCOME_SKIPPED = 'skipped';
    public const OUTCOME_REJECTED = 'rejected';

    /*
     * Why an agent's emailed reply was refused, as escalated-laravel names
     * them. The first two never send a notice: the address was forged or
     * names nobody, so there is no one trustworthy to tell.
     */
    public const REJECT_INVALID_ADDRESS = 'invalid_address';
    public const REJECT_UNKNOWN_USER = 'unknown_user';
    public const REJECT_TICKET_NOT_FOUND = 'ticket_not_found';
    public const REJECT_SENDER_MISMATCH = 'sender_mismatch';
    public const REJECT_NO_ACCESS = 'no_access';
    public const REJECT_DOMAIN_NOT_ALLOWED = 'domain_not_allowed';
    public const REJECT_NOT_AUTHENTICATED = 'not_authenticated';
    /** Header-based sender results, but no trusted authserv-id configured. */
    public const REJECT_AUTHENTICATION_NOT_CONFIGURED = 'authentication_not_configured';
    public const REJECT_EMPTY_BODY = 'empty_body';

    private const SILENT_REJECTIONS = [self::REJECT_INVALID_ADDRESS, self::REJECT_UNKNOWN_USER];

    /** First line that turns an agent's emailed reply into an internal note. */
    public const NOTE_COMMAND = '#note';

    private LoggerInterface $logger;

    public function __construct(
        private readonly InboundRouter $router,
        private readonly TicketService $tickets,
        ?LoggerInterface $logger = null,
        private readonly ?ManagerRegistry $doctrine = null,
        private readonly string $inboundSecret = '',
        private readonly ?InboundEmailSettings $settings = null,
        private readonly ?AgentReplyAccess $agentAccess = null,
        private readonly ?AgentReplyRejectionNotifier $notifier = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Process a parsed inbound message. Returns a ProcessResult
     * carrying the outcome (matched + reply id, new ticket id, or
     * skipped).
     */
    public function process(InboundMessage $message): ProcessResult
    {
        $id = trim($message->messageId ?? '');
        if ('' === $id || null === $this->doctrine) {
            return $this->route($message);
        }

        $manager = $this->doctrine->getManagerForClass(Ticket::class);
        if (!$manager instanceof EntityManagerInterface) {
            throw new \LogicException('Inbound mail requires the ticket entity manager.');
        }
        $db = $manager->getConnection();
        $table = $manager->getClassMetadata(InboundReceipt::class)->getTableName();
        $key = hash('sha256', self::normalizeEmail($message->fromEmail)."\0".$id);

        // Reserve the key before routing. A failure rolls back the reservation
        // and any ticket or reply flushed by the service in this transaction.
        try {
            return $db->transactional(function () use ($db, $table, $key, $message): ProcessResult {
                $db->insert($table, ['delivery_key' => $key, 'outcome' => 'pending']);
                $result = $this->route($message);
                $db->update($table, [
                    'outcome' => $result->outcome,
                    'ticket_id' => $result->ticketId,
                    'reply_id' => $result->replyId,
                    'reason' => $result->rejectionReason,
                ], ['delivery_key' => $key]);

                return $result;
            });
        } catch (UniqueConstraintViolationException $conflict) {
            // PostgreSQL requires the failed transaction to end before this read.
            $prior = $db->fetchAssociative('SELECT * FROM '.$table.' WHERE delivery_key = ?', [$key]);
            if (false === $prior) {
                throw $conflict;
            }

            return new ProcessResult(
                $prior['outcome'],
                null === $prior['ticket_id'] ? null : (int) $prior['ticket_id'],
                null === $prior['reply_id'] ? null : (int) $prior['reply_id'],
                [],
                $prior['reason'],
            );
        }
    }

    private function route(InboundMessage $message): ProcessResult
    {
        // A reply sent to a staff member's own Reply-To. Handled completely
        // here: it posts on the ticket as them or is rejected.
        $agentAddress = $this->agentReplyAddress($message);
        if (null !== $agentAddress) {
            // An out-of-office or other automatic answer is dropped, with no
            // notice, so two auto-responders cannot loop.
            if (self::isAutoReply($message)) {
                $this->logger->info('[InboundEmailService] Automatic reply to a staff reply address ignored');

                return new ProcessResult(outcome: self::OUTCOME_SKIPPED, ticketId: null, replyId: null, pendingAttachmentDownloads: []);
            }

            return $this->processAgentReply($message, $agentAddress);
        }

        $ticket = $this->router->resolveTicket($message);

        // A thread match alone is not enough: the sender must also be the
        // ticket's requester, and the author is always taken from the
        // ticket, never from the unauthenticated From header.
        if ($ticket instanceof Ticket && $this->isFromRequester($ticket, $message)) {
            $body = $this->requesterReplyBody($message);
            $reply = null === $ticket->getRequesterClass()
                ? $this->tickets->addInboundEmailReply($ticket, $body)
                : $this->tickets->addInboundEmailReply(
                    $ticket,
                    $body,
                    $ticket->getRequesterId(),
                    $ticket->getRequesterClass(),
                );

            $this->reopenAfterReply(
                $ticket,
                'requester',
                null !== $ticket->getRequesterClass() ? $ticket->getRequesterId() : null,
            );

            return new ProcessResult(
                outcome: self::OUTCOME_REPLIED_TO_EXISTING,
                ticketId: $ticket->getId(),
                replyId: $reply->getId(),
                pendingAttachmentDownloads: self::pendingDownloads($message),
            );
        }

        if ($ticket instanceof Ticket) {
            $this->logger->info(
                '[InboundEmailService] Inbound email matched ticket #{ticketId} but not its requester; opening a new ticket',
                ['ticketId' => $ticket->getId()]
            );
        }

        if (self::isNoiseEmail($message)) {
            return new ProcessResult(
                outcome: self::OUTCOME_SKIPPED,
                ticketId: null,
                replyId: null,
                pendingAttachmentDownloads: [],
            );
        }

        $subject = '' !== trim($message->subject) ? $message->subject : '(no subject)';
        $newTicket = $this->tickets->create([
            'subject' => $subject,
            'description' => $message->body(),
            'guest_name' => $message->fromName ?? $message->fromEmail,
            'guest_email' => $message->fromEmail,
            'priority' => Ticket::PRIORITY_MEDIUM,
        ]);

        $this->logger->info(
            '[InboundEmailService] Created ticket #{ticketId} from inbound email',
            ['ticketId' => $newTicket->getId()]
        );

        return new ProcessResult(
            outcome: self::OUTCOME_CREATED_NEW,
            ticketId: $newTicket->getId(),
            replyId: null,
            pendingAttachmentDownloads: self::pendingDownloads($message),
        );
    }

    /**
     * True when the From address is the ticket's requester: its guest
     * email, or the email of the requester user (loaded through the
     * requester class's entity manager), compared case-insensitively.
     * Staff identity is never derived from From: an agent replying by
     * email is not the requester, so the message becomes a new ticket.
     */
    private function isFromRequester(Ticket $ticket, InboundMessage $message): bool
    {
        $sender = self::normalizeEmail($message->fromEmail);
        if ('' === $sender) {
            return false;
        }

        $guestEmail = $ticket->getGuestEmail();
        if (null !== $guestEmail && self::normalizeEmail($guestEmail) === $sender) {
            return true;
        }

        $requesterClass = $ticket->getRequesterClass();
        $requesterId = $ticket->getRequesterId();
        if (null === $requesterClass || null === $requesterId || null === $this->doctrine || !class_exists($requesterClass)) {
            return false;
        }

        $requester = $this->doctrine->getManagerForClass($requesterClass)?->find($requesterClass, $requesterId);
        if (!is_object($requester) || !method_exists($requester, 'getEmail')) {
            return false;
        }

        return self::normalizeEmail((string) $requester->getEmail()) === $sender;
    }

    /**
     * Reopen a resolved or closed ticket after an emailed reply, as
     * `inbound_email.reopen_on_reply` says for this kind of reply: always
     * (resolved or closed), resolved_only, or never. The defaults keep a
     * requester's reply reopening the ticket, as escalated-laravel's
     * InboundEmailService::addReplyToTicket() does, and leave an agent's
     * alone. The replier is the causer; a guest has none. A transition the
     * ticket does not allow leaves it as it is.
     *
     * @param 'requester'|'agent' $kind
     */
    private function reopenAfterReply(Ticket $ticket, string $kind, int|string|null $causerId): void
    {
        $mode = $this->settings?->reopenOnReply($kind)
            ?? ('requester' === $kind ? InboundEmailSettings::REOPEN_ALWAYS : InboundEmailSettings::REOPEN_NEVER);
        $reopen = match ($mode) {
            InboundEmailSettings::REOPEN_ALWAYS => \in_array($ticket->getStatus(), [Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED], true),
            InboundEmailSettings::REOPEN_RESOLVED_ONLY => Ticket::STATUS_RESOLVED === $ticket->getStatus(),
            default => false,
        };
        if (!$reopen) {
            return;
        }

        try {
            $this->tickets->reopen($ticket, $causerId);
        } catch (\InvalidArgumentException $e) {
            $this->logger->info(
                '[InboundEmailService] Could not reopen ticket #{ticketId} from an inbound email reply: {reason}',
                ['ticketId' => $ticket->getId(), 'status' => $ticket->getStatus(), 'reason' => $e->getMessage()]
            );
        }
    }

    /**
     * A requester's reply as it is saved: whole, as before, unless
     * `strip_quoted_requester_replies` is on, when the quoted history is cut
     * (kept whole if nothing is left above the cut).
     */
    private function requesterReplyBody(InboundMessage $message): string
    {
        if (null === $this->settings || !$this->settings->stripQuotedRequesterReplies()) {
            return $message->body();
        }
        if (null !== $message->bodyText && '' !== $message->bodyText) {
            return QuotedReply::stripText($message->bodyText);
        }

        return HtmlSanitizer::sanitize(QuotedReply::stripHtml($message->bodyHtml ?? ''));
    }

    /**
     * Reserve old agent addresses even after the host turns off replies.
     */
    private function agentReplyAddress(InboundMessage $message): ?string
    {
        foreach ($message->recipientAddresses() as $address) {
            if (MessageIdUtil::isAgentReplyTo($address)) {
                return $address;
            }
        }

        return null;
    }

    /**
     * Post a staff member's emailed reply on the ticket, or reject it.
     *
     * Identity comes from the signed address alone. Every one of these must
     * hold, in this order, or the message is rejected with the reason shown:
     *
     *   1. the address MAC verifies                   invalid_address (no notice)
     *   2. the user it names exists                   unknown_user (no notice)
     *   3. the ticket it names exists                 ticket_not_found
     *   4. From equals the user's stored email        sender_mismatch
     *   5. the user is staff and may reply to the
     *      ticket (department / account scoping)      no_access
     *   6. From's domain is allowed, when a list is
     *      set (agent_replies.allowed_domains)        domain_not_allowed
     *   7. sender authentication passes, when
     *      agent_replies.require_authentication       not_authenticated, or
     *      (header results with no trusted
     *      authserv-id configured)                    authentication_not_configured
     *   8. text is left after cutting quoted history  empty_body
     *
     * A first line of exactly "#note" makes it an internal note.
     */
    private function processAgentReply(InboundMessage $message, string $address): ProcessResult
    {
        \assert(null !== $this->settings);

        $verified = MessageIdUtil::verifyAgentReplyTo($address, $this->inboundSecret);
        if (null === $verified || null === $this->settings || !$this->settings->agentRepliesEnabled()) {
            return $this->rejectAgentReply(self::REJECT_INVALID_ADDRESS);
        }
        [$ticketId, $userId] = $verified;

        $agent = $this->agentAccess?->user($userId);
        if (!$agent instanceof UserInterface) {
            return $this->rejectAgentReply(self::REJECT_UNKNOWN_USER, ticketId: $ticketId, userId: $userId);
        }
        $agentKey = $this->agentAccess?->key($agent, $userId) ?? $userId;

        $ticket = $this->router->findTicket($ticketId);
        if (!$ticket instanceof Ticket) {
            return $this->rejectAgentReply(self::REJECT_TICKET_NOT_FOUND, $agent, null, $ticketId, $agentKey);
        }

        $storedEmail = self::normalizeEmail((string) $this->agentAccess?->storedEmail($agent));
        if ('' === $storedEmail || self::normalizeEmail($message->fromEmail) !== $storedEmail) {
            return $this->rejectAgentReply(self::REJECT_SENDER_MISMATCH, $agent, $ticket, userId: $agentKey);
        }

        if (!$this->agentAccess?->canReply($agent, $agentKey, $ticket)) {
            return $this->rejectAgentReply(self::REJECT_NO_ACCESS, $agent, $ticket, userId: $agentKey);
        }

        $allowedDomains = $this->settings->agentRepliesAllowedDomains();
        if ([] !== $allowedDomains && !\in_array($message->fromDomain(), $allowedDomains, true)) {
            return $this->rejectAgentReply(self::REJECT_DOMAIN_NOT_ALLOWED, $agent, $ticket, userId: $agentKey);
        }

        if ($this->settings->agentRepliesRequireAuthentication()) {
            $result = SenderAuthentication::evaluate($message->authentication, $message->fromDomain(), $this->settings->trustedAuthservIds());
            if (SenderAuthentication::RESULT_PASS !== $result) {
                return $this->rejectAgentReply(
                    SenderAuthentication::RESULT_NOT_CONFIGURED === $result ? self::REJECT_AUTHENTICATION_NOT_CONFIGURED : self::REJECT_NOT_AUTHENTICATED,
                    $agent,
                    $ticket,
                    userId: $agentKey,
                );
            }
        }

        [$body, $isNote] = self::agentReplyBody($message);
        if ('' === trim(html_entity_decode(strip_tags($body), \ENT_QUOTES | \ENT_HTML5, 'UTF-8'))) {
            return $this->rejectAgentReply(self::REJECT_EMPTY_BODY, $agent, $ticket, userId: $agentKey);
        }

        // Through TicketService::addReply(), so `reply.created` fires and the
        // customer is mailed exactly as for a reply typed in the app. A note
        // raises `note.created` instead and mails no customer.
        $reply = $this->tickets->addReply($ticket, $agentKey, $body, $isNote, $agent::class);

        if (!$isNote) {
            $this->reopenAfterReply($ticket, 'agent', $agentKey);
        }

        $this->logger->info(
            '[InboundEmailService] Agent email reply posted on ticket #{ticketId}',
            ['ticketId' => $ticket->getId(), 'replyId' => $reply->getId(), 'internalNote' => $isNote]
        );

        return new ProcessResult(
            outcome: self::OUTCOME_REPLIED_TO_EXISTING,
            ticketId: $ticket->getId(),
            replyId: $reply->getId(),
            pendingAttachmentDownloads: self::pendingDownloads($message),
        );
    }

    /**
     * The text to post for an agent's emailed reply, with quoted history
     * cut, and whether it is an internal note.
     *
     * @return array{0: string, 1: bool}
     */
    public static function agentReplyBody(InboundMessage $message): array
    {
        if (null !== $message->bodyText && '' !== $message->bodyText) {
            return self::extractNoteCommand(QuotedReply::stripText($message->bodyText, keepWholeIfEmpty: false));
        }

        if (null !== $message->bodyHtml && '' !== $message->bodyHtml) {
            return self::extractNoteCommandFromHtml(HtmlSanitizer::sanitize(QuotedReply::stripHtml($message->bodyHtml, keepWholeIfEmpty: false)));
        }

        return ['', false];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private static function extractNoteCommand(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        foreach ($lines as $index => $line) {
            if ('' === trim($line)) {
                continue;
            }
            if (0 !== strcasecmp(trim($line), self::NOTE_COMMAND)) {
                return [$text, false];
            }
            unset($lines[$index]);

            return [trim(implode("\n", $lines)), true];
        }

        return [$text, false];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private static function extractNoteCommandFromHtml(string $html): array
    {
        $plain = (string) preg_replace('/<br\s*\/?>|<\/(p|div|li|h[1-6])>/i', "\n", $html);
        $plain = html_entity_decode(strip_tags($plain), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        [, $isNote] = self::extractNoteCommand($plain);
        if (!$isNote) {
            return [$html, false];
        }

        return [(string) preg_replace('/'.preg_quote(self::NOTE_COMMAND, '/').'\s*(<br\s*\/?>)?/i', '', $html, 1), true];
    }

    /**
     * Log a rejected agent reply and tell the staff member at their stored
     * address (rate-limited), unless the reason is one that sends no notice
     * or notices are turned off.
     */
    private function rejectAgentReply(
        string $reason,
        ?UserInterface $agent = null,
        ?Ticket $ticket = null,
        ?int $ticketId = null,
        int|string|null $userId = null,
    ): ProcessResult {
        $this->logger->warning(
            '[InboundEmailService] Agent email reply rejected: {reason}',
            ['reason' => $reason, 'ticketId' => $ticket?->getId() ?? $ticketId, 'userId' => $userId]
        );

        if (null !== $agent && null !== $userId && null !== $this->notifier
            && !\in_array($reason, self::SILENT_REJECTIONS, true)
            && (bool) $this->settings?->agentRepliesNotifyOnRejection()) {
            $storedEmail = $this->agentAccess?->storedEmail($agent);
            if (null !== $storedEmail) {
                try {
                    $this->notifier->notify($storedEmail, $userId, $reason, $ticket, $ticketId);
                } catch (\Throwable $e) {
                    $this->logger->warning('[InboundEmailService] Agent email reply rejection notice failed: {error}', ['error' => $e->getMessage()]);
                }
            }
        }

        return new ProcessResult(
            outcome: self::OUTCOME_REJECTED,
            ticketId: $ticket?->getId(),
            replyId: null,
            pendingAttachmentDownloads: [],
            rejectionReason: $reason,
        );
    }

    /**
     * An automatic answer (out-of-office, vacation, list mail): the
     * Auto-Submitted header (RFC 3834) other than "no", Precedence bulk,
     * junk or auto_reply, or an X-Autoreply / X-Autorespond header. Checked
     * for messages to a staff reply address, as escalated-laravel's
     * InboundEmailService::isAutoReply().
     */
    public static function isAutoReply(InboundMessage $message): bool
    {
        $headers = array_change_key_case($message->headers, \CASE_LOWER);
        $header = static fn (string $name): string => \is_scalar($headers[$name] ?? null) ? strtolower(trim((string) $headers[$name])) : '';

        $autoSubmitted = trim(explode(';', $header('auto-submitted'))[0]);
        if ('' !== $autoSubmitted && 'no' !== $autoSubmitted) {
            return true;
        }

        if (\in_array($header('precedence'), ['bulk', 'junk', 'auto_reply'], true)) {
            return true;
        }

        return '' !== $header('x-autoreply') || '' !== $header('x-autorespond');
    }

    private static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * Noise emails: empty body + empty subject, or common
     * bounce/no-reply / SNS confirmation senders.
     */
    public static function isNoiseEmail(InboundMessage $message): bool
    {
        if (0 === strcasecmp($message->fromEmail, 'no-reply@sns.amazonaws.com')) {
            return true;
        }

        return '' === trim($message->body()) && '' === trim($message->subject);
    }

    /**
     * Provider-hosted attachments the host app should download
     * out-of-band (Mailgun hosts content behind a URL for large
     * files). Empty when all attachments came inline.
     *
     * @return list<PendingAttachment>
     */
    private static function pendingDownloads(InboundMessage $message): array
    {
        $pending = [];
        foreach ($message->attachments as $attachment) {
            if (null !== $attachment->downloadUrl && '' !== $attachment->downloadUrl && null === $attachment->content) {
                $pending[] = new PendingAttachment(
                    name: $attachment->name,
                    contentType: $attachment->contentType,
                    sizeBytes: $attachment->sizeBytes,
                    downloadUrl: $attachment->downloadUrl,
                );
            }
        }

        return $pending;
    }
}
