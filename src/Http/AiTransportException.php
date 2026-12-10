<?php

declare(strict_types=1);

namespace Escalated\Symfony\Http;

/**
 * No response from an AI provider: the connection failed or timed out. An
 * HTTP error status is a response, not this.
 */
class AiTransportException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $timedOut = false)
    {
        parent::__construct($message);
    }
}
