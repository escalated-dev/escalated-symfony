<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

/**
 * A provider wire format. Drivers go through
 * {@see \Escalated\Symfony\Http\AiHttpClientInterface} only, so a test fakes
 * every provider call by replacing that one service.
 */
interface AiDriver
{
    /**
     * One completion: a system prompt and one user message, no tools.
     *
     * @throws AiProviderException
     */
    public function complete(AiEndpoint $endpoint, string $system, string $user, int $maxTokens, float $temperature): AiResult;

    /**
     * Model IDs the provider lists, sorted.
     *
     * @return list<string>
     *
     * @throws AiProviderException
     */
    public function models(AiEndpoint $endpoint): array;
}
