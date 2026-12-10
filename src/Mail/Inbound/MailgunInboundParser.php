<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

use Escalated\Symfony\Mail\SenderAuthentication;

/**
 * Parses Mailgun's inbound webhook payload into an
 * {@see InboundMessage}.
 *
 * <p>Mailgun POSTs {@code multipart/form-data} with snake-case field
 * names: {@code sender}, {@code recipient}, {@code subject},
 * {@code body-plain}, {@code body-html}, {@code Message-Id},
 * {@code In-Reply-To}, {@code References}, plus a JSON-encoded
 * {@code attachments} field.
 *
 * <p>Notes:
 * <ul>
 *   <li>Mailgun's {@code from} is typically
 *       {@code "Full Name <email@host>"} — extracts the display name
 *       portion separately and falls back to the {@code sender} field
 *       for the email. Strips surrounding quotes on the display name.</li>
 *   <li>Mailgun hosts attachment content behind a URL (large
 *       attachments); we carry the URL through in
 *       {@link InboundAttachment::$downloadUrl}.</li>
 *   <li>Malformed {@code attachments} JSON degrades gracefully
 *       (empty list).</li>
 * </ul>
 */
final class MailgunInboundParser implements InboundEmailParser
{
    /** Headers copied from message-headers into {@see InboundMessage::$headers}. */
    private const KEPT_HEADERS = ['to', 'delivered-to', 'x-original-to', 'auto-submitted', 'precedence', 'x-autoreply', 'x-autorespond'];

    public function name(): string
    {
        return 'mailgun';
    }

    public function parse(array $rawPayload): InboundMessage
    {
        $fromEmail = self::field($rawPayload, 'sender') ?? self::field($rawPayload, 'from') ?? '';
        $fromName = self::extractFromName(self::field($rawPayload, 'from'));

        $toEmail = self::field($rawPayload, 'recipient') ?? self::field($rawPayload, 'To') ?? '';

        $messageId = self::field($rawPayload, 'Message-Id');
        $inReplyTo = self::field($rawPayload, 'In-Reply-To');
        $references = self::field($rawPayload, 'References');

        $orderedHeaders = self::orderedHeaders(self::field($rawPayload, 'message-headers'));

        $headers = array_filter(
            [
                'Message-ID' => $messageId,
                'In-Reply-To' => $inReplyTo,
                'References' => $references,
            ],
            static fn ($v) => is_string($v) && '' !== $v,
        );
        // The recipient and auto-reply headers from message-headers, first
        // occurrence, for agent replies by email.
        foreach ($orderedHeaders as [$name, $value]) {
            if (\in_array(strtolower($name), self::KEPT_HEADERS, true)) {
                $headers[$name] ??= $value;
            }
        }

        return new InboundMessage(
            fromEmail: (string) $fromEmail,
            fromName: self::blankToNull($fromName),
            toEmail: (string) $toEmail,
            subject: (string) (self::field($rawPayload, 'subject') ?? ''),
            bodyText: self::blankToNull(self::field($rawPayload, 'body-plain')),
            bodyHtml: self::blankToNull(self::field($rawPayload, 'body-html')),
            messageId: self::blankToNull($messageId),
            inReplyTo: self::blankToNull($inReplyTo),
            references: self::blankToNull($references),
            headers: $headers,
            attachments: self::parseAttachments(self::field($rawPayload, 'attachments')),
            authentication: SenderAuthentication::fromOrderedHeaders($orderedHeaders),
        );
    }

    /**
     * message-headers as [name, value] pairs in message order, top first
     * (Mailgun sends a JSON list of pairs). Sender authentication reads only
     * the first Authentication-Results among them: it is the one the
     * receiving server added, and later ones arrived with the message.
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function orderedHeaders(?string $json): array
    {
        $decoded = null !== $json && '' !== $json ? json_decode($json, true) : null;
        $ordered = [];
        foreach (is_array($decoded) ? $decoded : [] as $header) {
            if (is_array($header) && 2 === count($header) && is_scalar($header[0] ?? null) && is_scalar($header[1] ?? null)) {
                $ordered[] = [(string) $header[0], (string) $header[1]];
            }
        }

        return $ordered;
    }

    private static function field(array $payload, string $key): ?string
    {
        $v = $payload[$key] ?? $payload[strtolower($key)] ?? null;

        return is_string($v) ? $v : (is_scalar($v) ? (string) $v : null);
    }

    private static function extractFromName(?string $raw): ?string
    {
        if (null === $raw || '' === $raw) {
            return null;
        }
        $angle = strpos($raw, '<');
        if (false === $angle || 0 === $angle) {
            return null;
        }
        $name = trim(substr($raw, 0, $angle));
        if ('' === $name) {
            return null;
        }
        // Strip surrounding quotes if present.
        if (strlen($name) >= 2 && str_starts_with($name, '"') && str_ends_with($name, '"')) {
            $name = substr($name, 1, -1);
        }

        return '' === $name ? null : $name;
    }

    /**
     * @return list<InboundAttachment>
     */
    private static function parseAttachments(?string $json): array
    {
        if (null === $json || '' === $json) {
            return [];
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return [];
        }
        $list = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $size = $entry['size'] ?? null;
            $list[] = new InboundAttachment(
                name: (string) ($entry['name'] ?? 'attachment'),
                contentType: (string) ($entry['content-type'] ?? 'application/octet-stream'),
                sizeBytes: is_numeric($size) ? (int) $size : null,
                content: null,
                downloadUrl: isset($entry['url']) && is_string($entry['url']) ? $entry['url'] : null,
            );
        }

        return $list;
    }

    private static function blankToNull(?string $value): ?string
    {
        return null === $value || '' === $value ? null : $value;
    }
}
