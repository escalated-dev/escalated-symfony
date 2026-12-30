<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

use Escalated\Symfony\Mail\HtmlSanitizer;
use Escalated\Symfony\Mail\SenderAuthentication;

/**
 * Transport-agnostic representation of an inbound email, independent
 * of the source adapter (Postmark, Mailgun, SES, IMAP, etc.).
 *
 * Adapters normalize their provider-specific webhook payload into
 * this shape; {@see InboundRouter} then maps it to an existing
 * ticket via canonical Message-ID parsing + signed Reply-To
 * verification.
 */
final class InboundMessage
{
    /**
     * @param array<string,string>      $headers
     * @param list<InboundAttachment>   $attachments
     * @param array<string, mixed>|null $authentication sender-authentication results from the receiving
     *                                                  server, shaped as {@see SenderAuthentication}
     *                                                  describes (spf, dkim, dmarc, ...), or null when the
     *                                                  parser has none
     */
    public function __construct(
        public readonly string $fromEmail,
        public readonly ?string $fromName,
        public readonly string $toEmail,
        public readonly string $subject,
        public readonly ?string $bodyText = null,
        public readonly ?string $bodyHtml = null,
        public readonly ?string $messageId = null,
        public readonly ?string $inReplyTo = null,
        public readonly ?string $references = null,
        public readonly array $headers = [],
        public readonly array $attachments = [],
        public readonly ?array $authentication = null,
    ) {
    }

    /**
     * Every address this message was delivered to, as far as we can tell:
     * the parser's recipient, then the To, Delivered-To and X-Original-To
     * headers, in that order, without duplicates (compared ignoring case;
     * the first spelling is kept, since a user id in the address may be
     * case-sensitive).
     *
     * @return list<string>
     */
    public function recipientAddresses(): array
    {
        $values = [$this->toEmail];
        foreach ($this->headers as $name => $value) {
            if (\in_array(strtolower((string) $name), ['to', 'delivered-to', 'x-original-to'], true)) {
                $values[] = $value;
            }
        }

        $addresses = [];
        foreach ($values as $value) {
            if (preg_match_all('/[^\s<>,;:"\'()]+@[^\s<>,;:"\'()]+/', (string) $value, $matches)) {
                foreach ($matches[0] as $address) {
                    $addresses[strtolower($address)] ??= $address;
                }
            }
        }

        return array_values($addresses);
    }

    /** The domain of the From address, lower-cased. */
    public function fromDomain(): string
    {
        $at = strrpos($this->fromEmail, '@');

        return false === $at ? '' : strtolower(trim(substr($this->fromEmail, $at + 1)));
    }

    /**
     * Best body content — plain text preferred, HTML fallback, reduced to
     * ordinary formatting.
     */
    public function body(): string
    {
        if (null !== $this->bodyText && '' !== $this->bodyText) {
            return $this->bodyText;
        }

        return HtmlSanitizer::sanitize($this->bodyHtml ?? '');
    }
}
