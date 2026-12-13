<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail\Inbound;

use Escalated\Symfony\Mail\Inbound\CurlAttachmentHttpClient;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class CurlAttachmentHttpClientTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testRequestsOnlyTheOriginalAttachmentUrl(): void
    {
        require __DIR__.'/fixtures/capture-curl-options.php';

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Captured attachment request options.');
        (new CurlAttachmentHttpClient())->get('https://provider.example/attachment');
    }
}
