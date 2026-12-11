<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail;

use Escalated\Symfony\Service\SettingsService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The two switches for ticket notification email. An admin setting in the
 * settings store wins; without one the bundle configuration
 * (`escalated.notifications.*`) decides, and both default to off, so an
 * existing install sends nothing new until someone turns them on.
 */
class TicketMailSettings
{
    /** Admin setting: email agents (assignee, followers) about ticket activity. */
    public const AGENTS = 'notify_agents_by_email';

    /** Admin setting: email the requester (guest or user) about their ticket. */
    public const REQUESTERS = 'notify_requesters_by_email';

    public function __construct(
        private readonly SettingsService $settings,
        #[Autowire('%escalated.notifications.agents_by_email%')]
        private readonly bool $agentsByEmail = false,
        #[Autowire('%escalated.notifications.requesters_by_email%')]
        private readonly bool $requestersByEmail = false,
    ) {
    }

    public function agents(): bool
    {
        return $this->resolve(self::AGENTS, $this->agentsByEmail);
    }

    public function requesters(): bool
    {
        return $this->resolve(self::REQUESTERS, $this->requestersByEmail);
    }

    /**
     * True or false for the usual spellings of a switch, else null.
     */
    public static function parse(mixed $value): ?bool
    {
        if (\is_bool($value)) {
            return $value;
        }
        if (\is_int($value)) {
            return 0 !== $value;
        }
        if (!\is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            '1', 'true', 'on', 'yes' => true,
            '0', 'false', 'off', 'no' => false,
            default => null,
        };
    }

    private function resolve(string $key, bool $configured): bool
    {
        try {
            $stored = self::parse($this->settings->get($key));
        } catch (\Throwable) {
            // The settings table is not migrated yet: the configuration decides.
            $stored = null;
        }

        return $stored ?? $configured;
    }
}
