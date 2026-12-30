<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Mail\HtmlSanitizer;
use Escalated\Symfony\Mail\QuotedReply;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerTest extends TestCase
{
    #[DataProvider('ordinaryFormatting')]
    public function testKeepsOrdinaryFormatting(string $html): void
    {
        self::assertSame($html, HtmlSanitizer::sanitize($html));
    }

    /** @return iterable<array{string}> */
    public static function ordinaryFormatting(): iterable
    {
        return [
            ['<p>Hello <b>world</b></p>'],
            ['Plain text, then <strong>bold</strong><br>and a line'],
            ['<p>Grüße aus Köln, 日本語 and 😀</p>'],
            ['<a href="https://example.com/a?b=1&amp;c=2">link</a> <a href="mailto:a@example.com">mail</a>'],
            ['<img width="10" src="cid:logo@example.com" alt="Logo">'],
            ['<table border="0" cellpadding="2"><tr><td style="color: #333; padding: 4px" align="left" colspan="2">x</td></tr></table>'],
            ['<p>5 &lt; 6 &amp; 7 &gt; 2</p>'],
        ];
    }

    #[DataProvider('bodies')]
    public function testKeepsOnlyWhatIsListed(string $html, string $expected): void
    {
        self::assertSame($expected, HtmlSanitizer::sanitize($html));
    }

    /** @return iterable<array{string, string}> */
    public static function bodies(): iterable
    {
        return [
            ['<img src="x"onerror="a()">', '<img>'],
            ['<img src="https://example.com/x.png"/onerror=a()>', '<img src="https://example.com/x.png">'],
            ['<a href="java&#115;cript:a()">x</a>', '<a>x</a>'],
            ["<a href=\"java\tscript:a()\">x</a>", '<a>x</a>'],
            ['<a href=" &#1;javascript:a()">x</a>', '<a>x</a>'],
            ['<a href="data:text/html,x">x</a>', '<a>x</a>'],
            ['<img src="data:image/svg+xml;base64,AAAA">', '<img>'],
            ['<img src="data:image/png;base64,AAAA">', '<img src="data:image/png;base64,AAAA">'],
            ['<p class="fixed" id="app" style="position:fixed;color:red;background:url(https://example.com/a)">x</p>', '<p style="color: red">x</p>'],
            ['<p style="margin-top:-500px;font-family:\'Segoe UI\', Arial">x</p>', '<p style="font-family: &#039;Segoe UI&#039;, Arial">x</p>'],
            ['<p title="&quot;&gt;&lt;script&gt;">x</p>', '<p title="&quot;&gt;&lt;script&gt;">x</p>'],
            ['<svg/><p>Body</p>', '<p>Body</p>'],
            ['<SVG width="1" height="1" /><p>Body</p>', '<p>Body</p>'],
            ['<svg width=1 /><p>Body</p>', '<p>Body</p>'],
            ['<math/><p>Body</p>', '<p>Body</p>'],
            ['<svg><path d="M0"/><g/><title/><style/></svg><p>Body</p>', '<p>Body</p>'],
            ['<embed src="https://example.com/a"><p>Body</p>', '<p>Body</p>'],
            ['<br/><p>Body</p>', '<br><p>Body</p>'],
            ['<img src="cid:logo"/><p>Body</p>', '<img src="cid:logo"><p>Body</p>'],
            // The slash means nothing on ordinary elements or in an unquoted value.
            ['<b/><i>Body</i>', '<b><i>Body</i></b>'],
            ['<svg width=1/><p>Body</p></svg><p>End</p>', '<p>End</p>'],
            ['<svg width= /><p>Body</p></svg><p>End</p>', '<p>End</p>'],
            ['<p>Before</p><!-- x<y --><p>After</p>', '<p>Before</p><p>After</p>'],
            ['<!-- it\'s <b title="> --><p>After</p>', '<p>After</p>'],
            ['<!--><p>After</p>', '<p>After</p>'],
            ['<!---><p>After</p>', '<p>After</p>'],
            ['<!-- x --!><p>After</p>', '<p>After</p>'],
            ['<!--[if mso]><p>Outlook</p><![endif]--><![if !mso]><p>After</p><![endif]>', '<p>After</p>'],
            ['<!--[if !mso]><!--><p>After</p><!--<![endif]-->', '<p>After</p>'],
            ['<![CDATA[ x<y > z ]]><p>After</p>', '<p>After</p>'],
            ['<![CDATA[ x><p>After</p>', '<p>After</p>'],
            ['<?xml version="1.0" encoding="UTF-16"?><p>After</p>', '<p>After</p>'],
            ['<!DOCTYPE html><p>After</p>', '<p>After</p>'],
            ['<style>a<b { content: "x" }</style><p>After</p>', '<p>After</p>'],
            ['<script>if (a<b) { c = "</p>"; d = \'<!--\' }</script ><p>After</p>', '<p>After</p>'],
            ['<title>a<b "</title><p>After</p>', '<p>After</p>'],
            ['<xmp>a<b "</xmp><iframe>a<b "</iframe><noembed>a<b "</noembed><noframes>a<b "</noframes><p>After</p>', '<p>After</p>'],
            ['<textarea>1 <b "2</textarea><p>After</p>', '1 &lt;b "2<p>After</p>'],
            ['<svg><style>a<b "</style><title>x</title></svg><p>After</p>', '<p>After</p>'],
            ['<svg><style></svg><p>After</p>', '<p>After</p>'],
            ['<svg><script></svg><p>After</p><style>a</style><p>End</p>', '<p>After</p><p>End</p>'],
            ['<svg><style></svg><p>After</p><style>p{}</style><p>End</p>', '<p>After</p><p>End</p>'],
            ['<math><title></math><p>After</p><title>x</title>', '<p>After</p>'],
            ['Hel<!-- x -->lo', 'Hello'],
            ['<b>Hel<!-- x --><!-- y --></b><?z?>lo<meta name="a"> there', '<b>Hel</b>lo there'],
            ['<table><!-- x --><tr><!-- y --><td>a</td></tr></table>', '<table><tr><td>a</td></tr></table>'],
            ['<svg><!-- </svg> <b " --></svg><p>After</p>', '<p>After</p>'],
            ['<!-- <svg> --><style/>a</style><p>After</p>', '<p>After</p>'],
            ['<p>1 < 2 <3 <_ x</p></p <!-- ><p>After</p>', '<p>1 &lt; 2 &lt;3 &lt;_ x</p><p>After</p>'],
        ];
    }

    public function testLimitsTheAttributesOfATag(): void
    {
        $many = '<p '.implode(' ', array_map(static fn (int $i): string => "a{$i}=1", range(1, 40000))).'>x</p>';
        $start = microtime(true);

        self::assertSame('<p>x</p>', HtmlSanitizer::sanitize($many));
        self::assertSame('x', strip_tags(QuotedReply::stripHtml($many.'<div class="gmail_quote">old</div>')));
        self::assertLessThan(20.0, microtime(true) - $start);
    }

    public function testGivesTheSameResultWhenRunTwice(): void
    {
        $once = HtmlSanitizer::sanitize('<div><p>a<div>b</div>&lt;img src=x&gt;<table><td>c</table><b><i>d</b></i>');

        self::assertSame($once, HtmlSanitizer::sanitize($once));
        self::assertStringContainsString('&lt;img src=x&gt;', $once);
    }
}
