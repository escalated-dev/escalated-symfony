<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp;

use Escalated\Symfony\Service\SettingsService;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The MCP server's admin settings (Admin > Settings > MCP, docs/mcp.md), read
 * from the settings store with `escalated.mcp.*` from the bundle
 * configuration as the fallback until an admin saves them, as
 * escalated-laravel's Support\McpSettings.
 */
class McpSettings
{
    public const ENABLED = 'mcp_enabled';
    public const ALLOW_CUSTOMER_REPLIES = 'mcp_allow_customer_replies';
    public const ALLOW_TICKET_UPDATES = 'mcp_allow_ticket_updates';

    /** The token kind (api_tokens.kind) of tokens made on the connect page. */
    public const TOKEN_KIND = 'mcp';

    /** Prefix of the names of those tokens. */
    public const TOKEN_NAME_PREFIX = 'MCP: ';

    public const ENDPOINT_ROUTE = 'escalated.api.mcp';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly UrlGeneratorInterface $urls,
        private readonly mixed $enabled = false,
        private readonly bool $allowCustomerReplies = false,
        private readonly bool $allowTicketUpdates = true,
    ) {
    }

    public function enabled(): bool
    {
        return $this->bool(self::ENABLED, (bool) $this->enabled);
    }

    public function allowCustomerReplies(): bool
    {
        return $this->bool(self::ALLOW_CUSTOMER_REPLIES, $this->allowCustomerReplies);
    }

    public function allowTicketUpdates(): bool
    {
        return $this->bool(self::ALLOW_TICKET_UPDATES, $this->allowTicketUpdates);
    }

    /**
     * @return array{mcp_enabled: bool, mcp_allow_customer_replies: bool, mcp_allow_ticket_updates: bool}
     */
    public function all(): array
    {
        return [
            self::ENABLED => $this->enabled(),
            self::ALLOW_CUSTOMER_REPLIES => $this->allowCustomerReplies(),
            self::ALLOW_TICKET_UPDATES => $this->allowTicketUpdates(),
        ];
    }

    /**
     * @param array<string, bool> $values
     */
    public function save(array $values): void
    {
        foreach ([self::ENABLED, self::ALLOW_CUSTOMER_REPLIES, self::ALLOW_TICKET_UPDATES] as $key) {
            if (\array_key_exists($key, $values)) {
                $this->settings->set($key, $values[$key] ? '1' : '0');
            }
        }
    }

    /** The absolute URL an MCP client connects to. */
    public function endpointUrl(): string
    {
        try {
            return $this->urls->generate(self::ENDPOINT_ROUTE, [], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RoutingException) {
            return '';
        }
    }

    /** The agent's "Connect an AI assistant" page, or null when this install serves no agent UI. */
    public function connectUrl(): ?string
    {
        try {
            return $this->urls->generate('escalated.agent.mcp.index');
        } catch (RoutingException) {
            return null;
        }
    }

    private function bool(string $key, bool $default): bool
    {
        try {
            $value = $this->settings->get($key);
        } catch (\Throwable) {
            // The settings table may not exist yet.
            return $default;
        }

        return null === $value ? $default : filter_var($value, \FILTER_VALIDATE_BOOLEAN);
    }
}
