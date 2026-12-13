<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Http;

use Escalated\Symfony\Http\CurlAiHttpClient;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CurlAiHttpClientTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testStopsWritingAtTheByteLimit(): void
    {
        require __DIR__.'/fixtures/provider-write-callback.php';

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Checked the response writer.');
        (new CurlAiHttpClient(4))->request('GET', 'https://provider.example/models', [], null, 5, 2);
    }
}
