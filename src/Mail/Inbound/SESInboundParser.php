<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

use Escalated\Symfony\Mail\AddressParser;
use Escalated\Symfony\Mail\SenderAuthentication;
use Psr\Log\LoggerInterface;

/**
 * Parses AWS SES inbound mail delivered via SNS HTTP subscription.
 * SES receipt rules publish to an SNS topic; host apps subscribe
 * via HTTP and SNS POSTs the envelope to the unified
 * {@code /escalated/webhook/email/inbound?adapter=ses} webhook.
 *
 * Handles two envelope types:
 *
 *   - {@code Type=SubscriptionConfirmation} — throws
 *     {@see SESSubscriptionConfirmationException} carrying the
 *     {@code SubscribeURL} that the host must GET out-of-band to
 *     activate the subscription.
 *   - {@code Type=Notification} — parses the JSON-encoded
 *     {@code Message} field for {@code mail.commonHeaders}
 *     (from/to/subject) and the {@code mail.headers} array
 *     (Message-ID / In-Reply-To / References). Falls back to
 *     {@code mail.headers} when {@code commonHeaders} doesn't
 *     surface a threading field.
 *
 * Best-effort MIME body extraction from the {@code content} field
 * when SES is configured with {@code action.type=SNS} (raw MIME for
 * {@code encoding=UTF8}, base64 for {@code encoding=BASE64}). Hand-rolled
 * splitter (no external MIME dep) handles single-part
 * {@code text/plain}, {@code text/html}, {@code multipart/alternative},
 * and {@code quoted-printable} transfer encoding.
 */
final class SESInboundParser implements InboundEmailParser
{
    private const MAX_ATTACHMENTS = 100;

    private const MAX_ATTACHMENT_BYTES = 40 * 1024 * 1024;

    public function __construct(
        private readonly ?\Closure $openStorage = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * The raw MIME of an SNS action notification. The action's encoding
     * is "BASE64" or "UTF8" (the default); the sample notification in the
     * SES documentation has none and carries raw MIME. Base64 is decoded;
     * anything else is raw MIME, except that content with no encoding which
     * is entirely valid base64 is still decoded, as earlier releases did.
     *
     * @param array<string, mixed> $action
     */
    private static function inlineMime(string $content, array $action): string
    {
        $encoding = strtoupper((string) ($action['encoding'] ?? ''));
        if ('BASE64' === $encoding || '' === $encoding) {
            $decoded = base64_decode($content, true);
            if (false !== $decoded) {
                return $decoded;
            }
        }

        return $content;
    }

    public function name(): string
    {
        return 'ses';
    }

    public function parse(array $rawPayload): InboundMessage
    {
        $type = (string) ($rawPayload['Type'] ?? '');

        match ($type) {
            'SubscriptionConfirmation' => throw new SESSubscriptionConfirmationException(topicArn: (string) ($rawPayload['TopicArn'] ?? ''), subscribeUrl: (string) ($rawPayload['SubscribeURL'] ?? ''), token: (string) ($rawPayload['Token'] ?? '')),
            'Notification' => null,
            default => throw new \InvalidArgumentException("Unsupported SNS envelope type: \"{$type}\""),
        };

        $messageJson = (string) ($rawPayload['Message'] ?? '');
        if ('' === $messageJson) {
            throw new \InvalidArgumentException('SES notification has no Message body');
        }

        $notification = json_decode($messageJson, true);
        if (!is_array($notification)) {
            throw new \InvalidArgumentException('SES notification Message is not valid JSON: '.json_last_error_msg());
        }

        $mail = is_array($notification['mail'] ?? null) ? $notification['mail'] : [];
        $common = is_array($mail['commonHeaders'] ?? null) ? $mail['commonHeaders'] : [];

        ['email' => $fromEmail, 'name' => $fromName] = self::sender($mail, $common);
        $toEmail = AddressParser::firstEmail(self::addressList($common['to'] ?? null));

        $subject = (string) ($common['subject'] ?? '');
        $headers = self::extractHeaders($mail);

        $messageId = self::blankToNull($common['messageId'] ?? null) ?? ($headers['Message-ID'] ?? null);
        $inReplyTo = self::blankToNull($common['inReplyTo'] ?? null) ?? ($headers['In-Reply-To'] ?? null);
        $references = self::blankToNull($common['references'] ?? null) ?? ($headers['References'] ?? null);

        $content = (string) ($notification['content'] ?? '');
        $action = is_array($notification['receipt']['action'] ?? null) ? $notification['receipt']['action'] : [];
        $stored = '' === $content ? SesStorage::read($action, $this->openStorage, $this->logger) : null;
        $attachments = [];
        if (null !== $stored) {
            $mime = (new \ZBateson\MailMimeParser\MailMimeParser())->parse($stored, true);
            $bodyText = $mime->getTextContent();
            $bodyHtml = $mime->getHtmlContent();
            $remaining = self::MAX_ATTACHMENT_BYTES;
            $dropped = 0;
            foreach ($mime->getAllAttachmentParts() as $part) {
                $data = $part->getContent();
                if (null === $data || count($attachments) >= self::MAX_ATTACHMENTS || strlen($data) > $remaining) {
                    ++$dropped;
                    continue;
                }
                $remaining -= strlen($data);
                $attachments[] = new InboundAttachment($part->getFilename() ?: 'attachment', $part->getContentType(), strlen($data), $data);
            }
            if ($dropped > 0) {
                $this->logger?->warning('[SESInboundParser] Dropped {dropped} attachment(s) from a stored SES message: over the limit of {max} attachments or {bytes} bytes, or unreadable.', [
                    'dropped' => $dropped,
                    'max' => self::MAX_ATTACHMENTS,
                    'bytes' => self::MAX_ATTACHMENT_BYTES,
                ]);
            }
        } else {
            [$bodyText, $bodyHtml] = self::extractBody(self::inlineMime($content, $action));
        }

        return new InboundMessage(
            fromEmail: $fromEmail,
            fromName: self::blankToNull($fromName),
            toEmail: $toEmail,
            subject: $subject,
            bodyText: $bodyText,
            bodyHtml: $bodyHtml,
            messageId: $messageId,
            inReplyTo: $inReplyTo,
            references: $references,
            headers: $headers,
            attachments: $attachments,
            authentication: self::authentication($notification, $mail),
        );
    }

    /**
     * Sender authentication from the SES receipt verdicts
     * (receipt.spfVerdict / dkimVerdict / dmarcVerdict). The SNS
     * notification is signed by AWS, so these are trusted; any
     * Authentication-Results header inside the message is not read.
     *
     * @return array<string, mixed>|null
     */
    private static function authentication(array $notification, array $mail): ?array
    {
        $receipt = is_array($notification['receipt'] ?? null) ? $notification['receipt'] : [];

        $dkimSignatures = [];
        foreach (is_array($mail['headers'] ?? null) ? $mail['headers'] : [] as $header) {
            if (is_array($header) && 0 === strcasecmp((string) ($header['name'] ?? ''), 'DKIM-Signature')) {
                $dkimSignatures[] = (string) ($header['value'] ?? '');
            }
        }

        return SenderAuthentication::fromSesReceipt($receipt, is_string($mail['source'] ?? null) ? $mail['source'] : null, $dkimSignatures)
            ?? ['source' => SenderAuthentication::SOURCE_SES];
    }

    /**
     * The one mailbox in the From header. SES also passes the header as it
     * was received, which is what its DMARC verdict covers: when that is
     * present it must be a single header naming the same address, or the
     * message has no identified sender.
     *
     * @param array<string, mixed> $mail
     * @param array<string, mixed> $common
     *
     * @return array{email: string, name: string}
     */
    private static function sender(array $mail, array $common): array
    {
        $listed = self::addressList($common['from'] ?? null);
        $sender = AddressParser::sender($listed);

        $received = [];
        foreach (is_array($mail['headers'] ?? null) ? $mail['headers'] : [] as $header) {
            if (is_array($header) && is_string($header['name'] ?? null) && 0 === strcasecmp(trim($header['name']), 'From')) {
                $received[] = AddressParser::sender(is_string($header['value'] ?? null) ? $header['value'] : '')['email'];
            }
        }

        if ([] === $received || (1 === count($received) && 0 === strcasecmp($received[0], $sender['email']))) {
            return $sender;
        }

        return ['email' => '', 'name' => mb_substr($listed, 0, 255)];
    }

    private static function addressList(mixed $list): string
    {
        return implode(', ', array_filter((array) $list, static fn (mixed $entry): bool => is_string($entry) && '' !== trim($entry)));
    }

    /**
     * Flatten {@code mail.headers} into a case-sensitive string map.
     * SES entries have shape {@code {"name":"X","value":"Y"}}.
     *
     * @return array<string, string>
     */
    private static function extractHeaders(array $mail): array
    {
        $out = [];
        $arr = $mail['headers'] ?? null;
        if (!is_array($arr)) {
            return $out;
        }
        foreach ($arr as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = $entry['name'] ?? null;
            $value = $entry['value'] ?? null;
            if (is_string($name) && is_string($value) && '' !== $name) {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /**
     * Extract {@code text/plain} + {@code text/html} parts from the raw
     * MIME. Returns {@code [null, null]} when content is absent,
     * malformed, or the MIME parse fails.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function extractBody(string $raw): array
    {
        if ('' === $raw) {
            return [null, null];
        }

        $split = self::splitHeaders($raw);
        if (null === $split) {
            return [null, null];
        }
        [$headers, $body] = $split;

        $contentType = $headers['content-type'] ?? 'text/plain';
        $transferEnc = $headers['content-transfer-encoding'] ?? '7bit';

        $lowerCt = strtolower($contentType);
        if (str_starts_with($lowerCt, 'multipart/')) {
            return self::walkMultipart($body, $contentType);
        }
        if (str_starts_with($lowerCt, 'text/html')) {
            return [null, self::decodeBody($body, $transferEnc)];
        }

        return [self::decodeBody($body, $transferEnc), null];
    }

    /**
     * @return array{0: array<string, string>, 1: string}|null
     */
    private static function splitHeaders(string $raw): ?array
    {
        $pos = strpos($raw, "\r\n\r\n");
        $skip = 4;
        if (false === $pos) {
            $pos = strpos($raw, "\n\n");
            $skip = 2;
        }
        if (false === $pos) {
            return null;
        }
        $headerBlock = substr($raw, 0, $pos);
        $body = substr($raw, $pos + $skip);

        $headers = [];
        foreach (preg_split('/\r?\n/', $headerBlock) ?: [] as $line) {
            if ('' === $line) {
                continue;
            }
            $colon = strpos($line, ':');
            if (false === $colon || 0 === $colon) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            $headers[$name] = $value;
        }

        return [$headers, $body];
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private static function walkMultipart(string $body, string $contentType): array
    {
        if (1 !== preg_match('/boundary\s*=\s*"?([^";\s]+)"?/i', $contentType, $m)) {
            return [null, null];
        }
        $delimiter = '--'.$m[1];
        $parts = explode($delimiter, $body);
        // Drop preamble (before first delimiter) + closing epilogue.
        array_shift($parts);
        $text = null;
        $html = null;

        foreach ($parts as $part) {
            $trimmed = ltrim($part, "\r\n");
            if ('' === $trimmed || str_starts_with($trimmed, '--')) {
                continue;
            }
            $partSplit = self::splitHeaders($trimmed);
            if (null === $partSplit) {
                continue;
            }
            [$partHeaders, $partBody] = $partSplit;
            $partType = strtolower($partHeaders['content-type'] ?? '');
            $partEnc = $partHeaders['content-transfer-encoding'] ?? '7bit';
            $decoded = self::decodeBody(rtrim($partBody, "\r\n"), $partEnc);

            if (str_starts_with($partType, 'text/plain') && null === $text) {
                $text = $decoded;
            } elseif (str_starts_with($partType, 'text/html') && null === $html) {
                $html = $decoded;
            }
        }

        return [$text, $html];
    }

    private static function decodeBody(string $body, string $transferEnc): string
    {
        $enc = strtolower(trim($transferEnc));
        if ('quoted-printable' === $enc) {
            return quoted_printable_decode($body);
        }
        if ('base64' === $enc) {
            $decoded = base64_decode($body, true);

            return false === $decoded ? $body : $decoded;
        }

        return $body;
    }

    private static function blankToNull(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        return '' === trim($value) ? null : $value;
    }
}
