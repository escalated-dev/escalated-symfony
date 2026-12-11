<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

use Escalated\Symfony\Entity\AiConnection;

/** Resolves a connection's driver name to its implementation. */
class AiDrivers
{
    public function __construct(
        private readonly OpenAiCompatibleDriver $openAiCompatible,
        private readonly AnthropicDriver $anthropic,
    ) {
    }

    public function for(AiEndpoint $endpoint): AiDriver
    {
        return match ($endpoint->driver) {
            AiConnection::DRIVER_OPENAI_COMPATIBLE => $this->openAiCompatible,
            AiConnection::DRIVER_ANTHROPIC => $this->anthropic,
            default => throw new \InvalidArgumentException(sprintf('Unknown AI driver [%s].', $endpoint->driver)),
        };
    }
}
