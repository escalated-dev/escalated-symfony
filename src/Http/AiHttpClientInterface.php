<?php

declare(strict_types=1);

namespace Escalated\Symfony\Http;

/**
 * The HTTP transport AI assist talks to providers through (docs/ai-assist.md).
 *
 * symfony/http-client is not a dependency of this bundle, so the default
 * implementation, {@see CurlAiHttpClient}, uses ext-curl. Tests replace this
 * service with a fake, so no test ever calls a real provider.
 */
interface AiHttpClientInterface
{
    /**
     * Send one request and return the response, whatever its status.
     * Redirects are never followed.
     *
     * @param 'GET'|'POST'          $method
     * @param array<string, string> $headers header name => value
     *
     * @return array{status: int, body: string}
     *
     * @throws AiTransportException when no response arrives (connection refused, DNS, timeout)
     */
    public function request(string $method, string $url, array $headers, ?string $body, int $timeout, int $connectTimeout): array;
}
