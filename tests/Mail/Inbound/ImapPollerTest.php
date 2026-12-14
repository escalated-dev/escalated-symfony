<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail\Inbound;

use Escalated\Symfony\Mail\Inbound\ImapPoller;
use Escalated\Symfony\Mail\Inbound\InboundEmailService;
use Escalated\Symfony\Mail\Inbound\InboundMessage;
use Escalated\Symfony\Mail\Inbound\ProcessResult;
use PHPUnit\Framework\TestCase;

final class ImapPollerTest extends TestCase
{
    public function testPreservesRoutingAndAcknowledgesOnlyAfterStorage(): void
    {
        $raw = "From: Reader <reader@example.org>\r\nTo: help@example.org\r\n"
            ."Delivered-To: first@example.org\r\nDelivered-To: reply+1.a2.0000000000000000@example.org\r\n"
            ."Subject: =?UTF-8?Q?Caf=C3=A9?=\r\nContent-Type: multipart/mixed; boundary=x\r\n\r\n"
            ."--x\r\nContent-Type: text/plain\r\n\r\nPlease help\r\n--x\r\nContent-Type: text/plain\r\n"
            ."Content-Disposition: attachment; filename=test.txt\r\nContent-Transfer-Encoding: base64\r\n\r\naGk=\r\n--x--\r\n";
        $seen = false;
        $ack = static function () use (&$seen): void { $seen = true; };
        $service = $this->createMock(InboundEmailService::class);
        $service->expects(self::exactly(2))->method('process')->willReturn(new ProcessResult(
            InboundEmailService::OUTCOME_CREATED_NEW, 42, null, []
        ));
        $poller = new ImapPoller($service);
        $save = static function (InboundMessage $message, ProcessResult $result) use (&$seen): void {
            self::assertFalse($seen);
            self::assertSame(42, $result->ticketId);
            self::assertSame('reader@example.org', $message->fromEmail);
            self::assertSame('Café', $message->subject);
            self::assertSame('fallback', $message->messageId);
            self::assertSame('Please help', trim($message->bodyText));
            self::assertContains('reply+1.a2.0000000000000000@example.org', $message->recipientAddresses());
            self::assertSame('hi', $message->attachments[0]->content);
        };
        self::assertFalse($poller->deliver($raw, 'fallback', $ack));
        self::assertFalse($seen);
        self::assertTrue($poller->deliver($raw, 'fallback', $ack, $save));
        self::assertTrue($seen);
    }

    public function testFailedWriteLeavesMessageUnread(): void
    {
        $service = $this->createMock(InboundEmailService::class);
        $service->expects(self::once())->method('process')->willThrowException(new \RuntimeException());
        $raw = "From: user@example.org\r\nTo: help@example.org\r\nMessage-ID: <123@example.org>\r\n\r\nHelp";
        self::assertFalse((new ImapPoller($service))->deliver($raw, 'fallback', static fn () => self::fail()));
    }
}
