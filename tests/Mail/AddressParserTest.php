<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Mail\AddressParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AddressParserTest extends TestCase
{
    #[DataProvider('senders')]
    public function testReadsTheOneSender(string $header, string $email, string $name): void
    {
        self::assertSame(['email' => $email, 'name' => $name], AddressParser::sender($header));
    }

    /** @return iterable<array{string, string, string}> */
    public static function senders(): iterable
    {
        return [
            ['jane@example.com', 'jane@example.com', ''],
            ['Jane Doe <jane@example.com>', 'jane@example.com', 'Jane Doe'],
            ['"Doe, Jane" <jane@example.com>', 'jane@example.com', 'Doe, Jane'],
            ['Doe, Jane <jane@example.com>', 'jane@example.com', 'Doe, Jane'],
            ['"other@example.com" <jane@example.com>', 'jane@example.com', 'other@example.com'],
            ['other@example.com, <jane@example.com>', '', 'other@example.com, <jane@example.com>'],
            ['<other@example.com> <jane@example.com>', '', '<other@example.com> <jane@example.com>'],
            ['Jane <jane@example.com (work)>', 'jane@example.com', 'Jane'],
            ['Jane <(work (main)) "j(d)"@example.com>', '"j(d)"@example.com', 'Jane'],
            ['Jane <jane@example.com (work) other@example.com>', '', 'Jane <jane@example.com (work) other@example.com>'],
            ['Jane <jane(work)@example.com>', '', 'Jane <jane(work)@example.com>'],
            ['jane@example.com(work).test', '', 'jane@example.com(work).test'],
            ['Jane <jane@example.com (Dept > 1 \\) ")>', 'jane@example.com', 'Jane'],
            ['Jane <jane@example.com (>', '', 'Jane <jane@example.com (>'],
            ['', '', ''],
        ];
    }
}
