<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Mail\MessageIdUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The agent Reply-To address, as escalated-laravel's AgentReplyToTest:
 * reply+{ticketId}.a{userId}.{mac16}@{domain}, the MAC being the first 16 hex
 * characters of HMAC-SHA256 over "{ticketId}|{userId}|agent".
 */
final class AgentReplyToTest extends TestCase
{
    public function testItIsBoundToTheTicketAndTheUser(): void
    {
        $address = MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'support.example.com');
        $expectedMac = substr(hash_hmac('sha256', '42|7|agent', 'secret'), 0, 16);

        self::assertSame("reply+42.a7.{$expectedMac}@support.example.com", $address);
        self::assertSame([42, '7'], MessageIdUtil::verifyAgentReplyTo($address, 'secret'));
        self::assertTrue(MessageIdUtil::isAgentReplyTo($address));
    }

    #[DataProvider('userIds')]
    public function testUuidAndUlidUserIdsKeepTheirSpelling(string $userId): void
    {
        $address = MessageIdUtil::buildAgentReplyTo(5, $userId, 'secret', 'd.test');

        self::assertSame([5, $userId], MessageIdUtil::verifyAgentReplyTo($address, 'secret'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function userIds(): iterable
    {
        yield 'uuid' => ['9b2f3c1e-2d4a-4b8e-9f00-1a2b3c4d5e6f'];
        yield 'ulid' => ['01HZX3M4N5P6Q7R8S9T0VWXYZA'];
    }

    public function testAUserIdThatCannotBeWrittenIntoAnAddressGetsNone(): void
    {
        self::assertNull(MessageIdUtil::buildAgentReplyTo(5, 'a.b@c', 'secret', 'd.test'));
    }

    public function testATamperedOrRepointedAddressIsRejected(): void
    {
        $address = (string) MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'd.test');
        $mac = substr(explode('@', $address)[0], -16);

        self::assertNull(MessageIdUtil::verifyAgentReplyTo("reply+42.a8.{$mac}@d.test", 'secret'));
        self::assertNull(MessageIdUtil::verifyAgentReplyTo("reply+43.a7.{$mac}@d.test", 'secret'));
        self::assertNull(MessageIdUtil::verifyAgentReplyTo('reply+42.a7.0000000000000000@d.test', 'secret'));
        self::assertNull(MessageIdUtil::verifyAgentReplyTo($address, 'other-secret'));
        self::assertNull(MessageIdUtil::verifyAgentReplyTo($address, ''));
        // Shortened MACs are not accepted.
        self::assertNull(MessageIdUtil::verifyAgentReplyTo('reply+42.a7.'.substr($mac, 0, 8).'@d.test', 'secret'));
    }

    public function testAnUpperCasedMacIsAccepted(): void
    {
        $address = (string) MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'd.test');

        self::assertSame([42, '7'], MessageIdUtil::verifyAgentReplyTo(strtoupper($address), 'secret'));
    }

    public function testTheRequesterAndAgentFormatsStayApart(): void
    {
        $requester = MessageIdUtil::buildReplyTo(42, 'secret', 'd.test');
        $agent = MessageIdUtil::buildAgentReplyTo(42, 7, 'secret', 'd.test');

        self::assertFalse(MessageIdUtil::isAgentReplyTo($requester));
        self::assertNull(MessageIdUtil::verifyAgentReplyTo($requester, 'secret'));
        self::assertNull(MessageIdUtil::verifyReplyTo($agent, 'secret'));
        self::assertSame(42, MessageIdUtil::verifyReplyTo($requester, 'secret'));
    }
}
