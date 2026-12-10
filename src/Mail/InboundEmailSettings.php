<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail;

use Escalated\Symfony\Service\SettingsService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Inbound email options an admin can change on the Settings page, as
 * escalated-laravel's Support\InboundEmailSettings.
 *
 * Each one reads the stored setting first and falls back to the bundle
 * configuration (`escalated.inbound_email.*`), so a host that never opens the
 * Settings page keeps whatever its configuration says.
 *
 * Setting key                           Configuration key (escalated.inbound_email.)
 * agent_replies_enabled                 agent_replies.enabled
 * agent_replies_require_authentication  agent_replies.require_authentication
 * agent_replies_allowed_domains         agent_replies.allowed_domains
 * agent_replies_notify_on_rejection     agent_replies.notify_on_rejection
 * agent_replies_trusted_authserv_ids    agent_replies.trusted_authserv_ids
 * reopen_on_requester_reply             reopen_on_reply.requester
 * reopen_on_agent_reply                 reopen_on_reply.agent
 * strip_quoted_requester_replies        strip_quoted_requester_replies
 */
class InboundEmailSettings
{
    public const AGENT_REPLIES_ENABLED = 'agent_replies_enabled';
    public const AGENT_REPLIES_REQUIRE_AUTHENTICATION = 'agent_replies_require_authentication';
    public const AGENT_REPLIES_ALLOWED_DOMAINS = 'agent_replies_allowed_domains';
    public const AGENT_REPLIES_NOTIFY_ON_REJECTION = 'agent_replies_notify_on_rejection';
    public const AGENT_REPLIES_TRUSTED_AUTHSERV_IDS = 'agent_replies_trusted_authserv_ids';
    public const REOPEN_ON_REQUESTER_REPLY = 'reopen_on_requester_reply';
    public const REOPEN_ON_AGENT_REPLY = 'reopen_on_agent_reply';
    public const STRIP_QUOTED_REQUESTER_REPLIES = 'strip_quoted_requester_replies';

    /** Agent reply by email, which also needs `escalated.inbound_secret`. */
    public const AGENT_REPLY_KEYS = [
        self::AGENT_REPLIES_ENABLED,
        self::AGENT_REPLIES_REQUIRE_AUTHENTICATION,
        self::AGENT_REPLIES_ALLOWED_DOMAINS,
        self::AGENT_REPLIES_NOTIFY_ON_REJECTION,
        self::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS,
    ];

    /** How any emailed reply is handled. */
    public const REPLY_HANDLING_KEYS = [
        self::REOPEN_ON_REQUESTER_REPLY,
        self::REOPEN_ON_AGENT_REPLY,
        self::STRIP_QUOTED_REQUESTER_REPLIES,
    ];

    /** Reopen a resolved or closed ticket. */
    public const REOPEN_ALWAYS = 'always';

    /** Reopen a resolved ticket; leave a closed one closed. */
    public const REOPEN_RESOLVED_ONLY = 'resolved_only';

    /** Never change the status. */
    public const REOPEN_NEVER = 'never';

    public const REOPEN_MODES = [self::REOPEN_ALWAYS, self::REOPEN_RESOLVED_ONLY, self::REOPEN_NEVER];

    /** Defaults when neither a setting nor the configuration gives a valid value. */
    private const REOPEN_DEFAULTS = ['requester' => self::REOPEN_ALWAYS, 'agent' => self::REOPEN_NEVER];

    /**
     * @param array<string, mixed> $config the `escalated.inbound_email` configuration
     */
    public function __construct(
        private readonly ?SettingsService $settings = null,
        #[Autowire('%escalated.inbound_email%')]
        private readonly array $config = [],
    ) {
    }

    public function agentRepliesEnabled(): bool
    {
        return $this->bool(self::AGENT_REPLIES_ENABLED, (bool) ($this->config['agent_replies']['enabled'] ?? false));
    }

    public function agentRepliesRequireAuthentication(): bool
    {
        return $this->bool(self::AGENT_REPLIES_REQUIRE_AUTHENTICATION, (bool) ($this->config['agent_replies']['require_authentication'] ?? true));
    }

    public function agentRepliesNotifyOnRejection(): bool
    {
        return $this->bool(self::AGENT_REPLIES_NOTIFY_ON_REJECTION, (bool) ($this->config['agent_replies']['notify_on_rejection'] ?? true));
    }

    /**
     * Sender domains allowed to post agent replies, lower-cased. Empty means
     * any domain. Stored as text separated by commas, spaces or new lines;
     * the configuration gives a list.
     *
     * @return list<string>
     */
    public function agentRepliesAllowedDomains(): array
    {
        return self::parseDomains($this->stored(self::AGENT_REPLIES_ALLOWED_DOMAINS)
            ?? ($this->config['agent_replies']['allowed_domains'] ?? []));
    }

    /**
     * Authentication-Results authserv-ids to trust, lower-cased: the names
     * the host's own receiving mail server writes. Empty means no header is
     * trusted, so agent replies through Postmark or Mailgun cannot pass
     * sender authentication. SES verdicts do not need it. See
     * docs/agent-email-replies.md.
     *
     * @return list<string>
     */
    public function trustedAuthservIds(): array
    {
        return self::parseDomains($this->stored(self::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS)
            ?? ($this->config['agent_replies']['trusted_authserv_ids'] ?? []));
    }

    /**
     * How an emailed reply changes a resolved or closed ticket.
     *
     * @param 'requester'|'agent' $kind
     *
     * @return 'always'|'resolved_only'|'never'
     */
    public function reopenOnReply(string $kind): string
    {
        $default = self::REOPEN_DEFAULTS[$kind] ?? self::REOPEN_NEVER;
        $configured = $this->config['reopen_on_reply'][$kind] ?? $default;
        $configured = \in_array($configured, self::REOPEN_MODES, true) ? $configured : $default;

        $stored = $this->stored('reopen_on_'.$kind.'_reply');

        return \in_array($stored, self::REOPEN_MODES, true) ? $stored : $configured;
    }

    /**
     * Whether quoted history is cut from a requester's emailed reply. An
     * agent's emailed reply is always cut.
     */
    public function stripQuotedRequesterReplies(): bool
    {
        return $this->bool(self::STRIP_QUOTED_REQUESTER_REPLIES, (bool) ($this->config['strip_quoted_requester_replies'] ?? false));
    }

    /**
     * Whether notifications carry the "reply above this line" marker. Only
     * when something cuts at it, so mail is unchanged for installs that use
     * neither option.
     */
    public function replyMarkerEnabled(): bool
    {
        return $this->agentRepliesEnabled() || $this->stripQuotedRequesterReplies();
    }

    /**
     * Domains or mail server names from a list or from text separated by
     * commas, semicolons, spaces or new lines: trimmed, lower-cased, without
     * a leading "@" or trailing dot, without repeats.
     *
     * @return list<string>
     */
    public static function parseDomains(mixed $value): array
    {
        $items = \is_array($value) ? $value : preg_split('/[\s,;]+/', \is_scalar($value) ? (string) $value : '', -1, \PREG_SPLIT_NO_EMPTY);

        $domains = [];
        foreach ($items ?: [] as $item) {
            $domain = \is_scalar($item) ? strtolower(trim((string) $item, " \t\n\r\0\x0B@.")) : '';
            if ('' !== $domain) {
                $domains[$domain] = $domain;
            }
        }

        return array_values($domains);
    }

    private function bool(string $key, bool $configured): bool
    {
        return TicketMailSettings::parse($this->stored($key)) ?? $configured;
    }

    private function stored(string $key): ?string
    {
        if (null === $this->settings) {
            return null;
        }

        try {
            return $this->settings->get($key);
        } catch (\Throwable) {
            // The settings table is not migrated yet: the configuration decides.
            return null;
        }
    }
}
