<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Mail\QuotedReply;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cutting quoted history off emailed replies, against the real Outlook, Gmail
 * and Apple Mail bodies escalated-laravel tests with
 * (tests/Fixtures/email-replies, CRLF kept where the client sent it).
 */
final class QuotedReplyTest extends TestCase
{
    public static function fixture(string $name): string
    {
        return (string) file_get_contents(\dirname(__DIR__).'/Fixtures/email-replies/'.$name);
    }

    #[DataProvider('textReplies')]
    public function testOnlyTheNewTextOfAPlainTextReplyIsKept(string $fixture, string $expected): void
    {
        self::assertSame($expected, QuotedReply::stripText(self::fixture($fixture)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function textReplies(): iterable
    {
        yield 'Gmail, attribution wrapped over two lines' => ['gmail.txt', "I've reset the printer queue. Can you try again and let me know?\n\nDana"];
        yield 'Apple Mail on iOS, quoted attribution' => ['apple-ios.txt', "Thanks, that fixed it.\n\nSent from my iPhone"];
        yield 'Apple Mail on macOS' => ['apple-macos.txt', "Will do, I'll send the label today."];
        yield 'Outlook, From/Sent block under a rule' => ['outlook.txt', "Hi Sam,\n\nThe replacement ships Monday.\n\nRegards,\nDana Agent"];
        yield 'Outlook, Original Message line' => ['outlook-original-message.txt', 'Approved, go ahead with the refund.'];
    }

    public function testItCutsAtTheMarkerLineAlone(): void
    {
        self::assertSame('Sounds good.', QuotedReply::stripText("Sounds good.\n\n##- Reply above this line -##\nOld text"));
        self::assertSame('Ja.', QuotedReply::stripText("Ja.\n> ##- Oberhalb dieser Zeile antworten -##\n> Alt"));
        self::assertSame('##- Reply above this line -##', QuotedReply::markerLine());
    }

    public function testABodyWithoutQuotedHistoryIsUnchanged(): void
    {
        $body = "Line one\n\nOn second thought, keep it open.\nThanks";

        self::assertSame($body, QuotedReply::stripText($body));
    }

    public function testTheWholeBodyIsKeptWhenNothingIsAboveTheQuoteUnlessToldNotTo(): void
    {
        $body = "On Tue, Dec 9, 2026 at 10:15 AM Acme <a@b.c> wrote:\n> old\n\nMy answer below the quote.";

        self::assertSame($body, QuotedReply::stripText($body));
        self::assertSame('', QuotedReply::stripText($body, keepWholeIfEmpty: false));
    }

    /**
     * @param list<string> $kept
     * @param list<string> $removed
     */
    #[DataProvider('htmlReplies')]
    public function testTheFormattingAboveTheCutIsKeptInAnHtmlReply(string $fixture, array $kept, array $removed): void
    {
        $html = QuotedReply::stripHtml(self::fixture($fixture));

        foreach ($kept as $fragment) {
            self::assertStringContainsString($fragment, $html);
        }
        foreach ($removed as $fragment) {
            self::assertStringNotContainsString($fragment, $html);
        }
    }

    /**
     * @return iterable<string, array{string, list<string>, list<string>}>
     */
    public static function htmlReplies(): iterable
    {
        yield 'Gmail' => ['gmail.html', ['<b>Can you try again</b>', 'Dana'], ['gmail_quote', 'wrote:', 'Reply above this line', 'still smoking']];
        yield 'Outlook' => ['outlook.html', ['<i>Monday</i>', 'Dana'], ['From:', 'divRplyFwdMsg', 'Reply above this line', 'ESC-00042']];
        yield 'Apple Mail' => ['apple.html', ['<u>fixed</u>', 'Sent from my iPhone'], ['wrote:', 'blockquote', 'Reply above this line']];
    }
}
