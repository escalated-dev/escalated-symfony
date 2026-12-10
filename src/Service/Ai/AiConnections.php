<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

use Escalated\Symfony\Entity\AiConnection;
use Escalated\Symfony\Security\SecretSealer;

/**
 * Seals and opens AI connection keys with the bundle's at-rest encryption
 * ({@see SecretSealer}, a key derived from `kernel.secret` for this purpose).
 */
class AiConnections
{
    public function __construct(private readonly SecretSealer $sealer)
    {
    }

    public function setApiKey(AiConnection $connection, ?string $plain): void
    {
        $connection->setSealedApiKey(null === $plain || '' === $plain ? null : $this->sealer->seal($plain, AiConnection::KEY_CONTEXT));
    }

    /** The plain key, or null when none is saved (or it no longer opens). */
    public function apiKey(AiConnection $connection): ?string
    {
        return $this->sealer->open($connection->getSealedApiKey(), AiConnection::KEY_CONTEXT);
    }

    public function endpoint(AiConnection $connection): AiEndpoint
    {
        return new AiEndpoint($connection->getDriver(), $connection->getBaseUrl(), $connection->getModel(), $this->apiKey($connection));
    }
}
