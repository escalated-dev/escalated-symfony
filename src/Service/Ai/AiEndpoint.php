<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

/**
 * What a driver needs for one call: the driver, base URL, model and the
 * plain API key. Built from a saved connection by {@see AiConnections}, or
 * from the admin form's unsaved values for "Test connection" and "Fetch
 * models". Never stored or serialized.
 */
final class AiEndpoint
{
    public function __construct(
        public readonly string $driver,
        public readonly string $baseUrl,
        public readonly string $model,
        public readonly ?string $apiKey = null,
    ) {
    }

    public function host(): string
    {
        return strtolower((string) parse_url($this->baseUrl, \PHP_URL_HOST));
    }
}
