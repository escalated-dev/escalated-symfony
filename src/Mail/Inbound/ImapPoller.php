<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

use Escalated\Symfony\Mail\SenderAuthentication;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\MailMimeParser;

/** Poll one dedicated mailbox from a host-scheduled job. */
final class ImapPoller
{
    private const MAX_BYTES = 10 * 1024 * 1024;

    public function __construct(private readonly InboundEmailService $inbound)
    {
    }

    /**
     * @param callable(InboundMessage, ProcessResult): void|null $saveAttachments
     *
     * @return array{completed: int, leftUnread: int}
     */
    public function poll(string $host, string $username, #[\SensitiveParameter] string $password, string $mailbox = 'INBOX', int $port = 993, int $limit = 25, ?callable $saveAttachments = null): array
    {
        if (!filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || $port < 1 || $port > 65535 || $limit < 1 || $limit > 100
            || '' === $username || '' === $password || '' === $mailbox
            || preg_match('/[{}\x00-\x1f]/', $mailbox)) {
            throw new \InvalidArgumentException('Invalid IMAP configuration.');
        }
        if (!extension_loaded('imap')) {
            throw new \LogicException('Install ext-imap to poll a mailbox.');
        }
        $target = sprintf('{%s:%d/imap/ssl/validate-cert}%s', $host, $port, $mailbox);
        $connection = imap_open($target, $username, $password, 0, 1);
        if (false === $connection) {
            throw new \RuntimeException('Cannot connect to the IMAP mailbox.');
        }

        try {
            $status = imap_status($connection, $target, SA_UIDVALIDITY);
            if (false === $status || ($status->uidvalidity ?? 0) < 1) {
                throw new \RuntimeException('Mailbox has no UIDVALIDITY.');
            }
            $scope = [$host, $port, $username, $mailbox, $status->uidvalidity];
            $uids = imap_search($connection, 'UNSEEN SMALLER '.(self::MAX_BYTES + 1), SE_UID);
            $batch = array_slice($uids ?: [], 0, $limit);
            $completed = 0;

            foreach ($batch as $uid) {
                $headers = imap_fetchheader($connection, $uid, FT_UID);
                $body = imap_body($connection, $uid, FT_UID | FT_PEEK);
                if (false === $headers || false === $body) {
                    continue;
                }
                $id = '<imap-'.hash('sha256', serialize([...$scope, $uid])).'@escalated.local>';
                $ack = static function () use ($connection, $uid): void {
                    if (!imap_setflag_full($connection, (string) $uid, '\\Seen', ST_UID)) {
                        throw new \RuntimeException('Cannot mark delivery seen.');
                    }
                };
                if ($this->deliver(rtrim($headers, "\r\n")."\r\n\r\n".$body, $id, $ack, $saveAttachments)) {
                    ++$completed;
                }
            }

            return ['completed' => $completed, 'leftUnread' => count($batch) - $completed];
        } finally {
            imap_close($connection);
        }
    }

    /** @internal */
    public function deliver(string $raw, string $fallbackId, callable $ack, ?callable $saveAttachments = null): bool
    {
        try {
            $message = $this->parse($raw, $fallbackId);
            $result = $this->inbound->process($message);
            if ([] !== $message->attachments && in_array($result->outcome, [
                InboundEmailService::OUTCOME_CREATED_NEW,
                InboundEmailService::OUTCOME_REPLIED_TO_EXISTING,
            ], true)) {
                if (null === $saveAttachments || false === $saveAttachments($message, $result)) {
                    return false;
                }
            }
            $ack();

            return true;
        } catch (\Exception) {
            return false;
        }
    }

    private function parse(string $raw, string $fallbackId): InboundMessage
    {
        if (strlen($raw) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Oversized IMAP message.');
        }
        $mail = (new MailMimeParser())->parse($raw, true);
        $from = $mail->getHeader('From');
        if (!$from instanceof AddressHeader || 1 !== count($mail->getAllHeadersByName('From')) || 1 !== count($from->getAddresses())) {
            throw new \InvalidArgumentException('Expected a single sender.');
        }
        $sender = $from->getAddresses()[0];
        $ordered = [];
        $headers = [];
        foreach ($mail->getAllHeaders() as $header) {
            $key = strtolower($header->getName());
            $value = trim(preg_replace('/\r?\n[ \t]+/', ' ', $header->getRawValue()));
            $ordered[] = [$key, $value];
            if (isset($headers[$key]) && in_array($key, ['to', 'x-original-to', 'delivered-to'], true)) {
                $headers[$key] .= ', '.$value;
            } else {
                $headers[$key] ??= $value;
            }
        }
        $attachments = [];
        $remaining = self::MAX_BYTES;
        foreach ($mail->getAllAttachmentParts() as $part) {
            $content = $part->getContent();
            if (null === $content || count($attachments) >= 100 || ($remaining -= strlen($content)) < 0) {
                throw new \InvalidArgumentException('Invalid IMAP attachment.');
            }
            $attachments[] = new InboundAttachment($part->getFilename() ?: 'attachment', $part->getContentType(), strlen($content), $content);
        }

        return new InboundMessage(
            fromEmail: $sender->getEmail(),
            fromName: $sender->getName(),
            toEmail: $headers['to'] ?? '',
            subject: $mail->getHeaderValue('Subject') ?? '',
            bodyText: $mail->getTextContent(),
            bodyHtml: $mail->getHtmlContent(),
            messageId: ($headers['message-id'] ?? '') ?: $fallbackId,
            inReplyTo: $headers['in-reply-to'] ?? null,
            references: $headers['references'] ?? null,
            headers: $headers,
            attachments: $attachments,
            authentication: SenderAuthentication::fromOrderedHeaders($ordered),
        );
    }
}
