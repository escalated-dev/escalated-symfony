<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

// Capture the transport configuration before cURL sends a request.
function curl_setopt_array(\CurlHandle $handle, array $options): bool
{
    \PHPUnit\Framework\Assert::assertFalse($options[\CURLOPT_FOLLOWLOCATION] ?? false);

    throw new \LogicException('Captured attachment request options.');
}
