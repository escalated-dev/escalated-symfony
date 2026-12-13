<?php

declare(strict_types=1);

namespace Escalated\Symfony\Http;

use PHPUnit\Framework\Assert;

function curl_setopt_array(\CurlHandle $handle, array $options): bool
{
    $write = $options[\CURLOPT_WRITEFUNCTION] ?? null;
    Assert::assertIsCallable($write);
    Assert::assertSame(4, $write($handle, 'data'));
    Assert::assertSame(0, $write($handle, 'x'));

    throw new \LogicException('Checked the response writer.');
}
