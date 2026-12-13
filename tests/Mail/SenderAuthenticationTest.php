<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Mail\Inbound\MailgunInboundParser;
use Escalated\Symfony\Mail\Inbound\PostmarkInboundParser;
use Escalated\Symfony\Mail\Inbound\SESInboundParser;
use Escalated\Symfony\Mail\SenderAuthentication;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Sender authentication for agent replies by email, as escalated-laravel's
 * SenderAuthenticationTest: RFC 8601 parsing, SES verdicts, the
 * DMARC-or-aligned-SPF-and-DKIM rule, and which results are trusted.
 */
final class SenderAuthenticationTest extends TestCase
{
    private const GOOGLE_RESULTS = 'mx.google.com; dkim=pass header.i=@example.com header.s=s1 header.b=abc; '
        .'spf=pass (google.com: domain of dana@example.com designates 192.0.2.1 as permitted sender) smtp.mailfrom=dana@example.com; '
        .'dmarc=pass (p=REJECT sp=REJECT dis=NONE) header.from=example.com';

    public function testMissingSesVerdictsIgnoreTheHeaderTrustList(): void
    {
        $message = ['mail' => ['source' => 'dana@example.com'], 'receipt' => []];
        $parsed = (new SESInboundParser())->parse(['Type' => 'Notification', 'Message' => json_encode($message, \JSON_THROW_ON_ERROR)]);

        self::assertSame(SenderAuthentication::RESULT_NOT_CONFIGURED, SenderAuthentication::evaluate($parsed->authentication, 'example.com', ['mx.example.com']));
    }

    public function testItParsesAnAuthenticationResultsHeader(): void
    {
        $result = SenderAuthentication::fromAuthenticationResults(self::GOOGLE_RESULTS);

        self::assertSame([
            'source' => 'authentication-results',
            'authserv_id' => 'mx.google.com',
            'spf' => 'pass',
            'spf_domain' => 'example.com',
            'dkim' => 'pass',
            'dkim_domains' => ['example.com'],
            'dmarc' => 'pass',
            'dmarc_domain' => 'example.com',
        ], $result);
    }

    public function testItPassesWhenDmarcPassesForTheFromDomain(): void
    {
        $result = SenderAuthentication::fromAuthenticationResults(self::GOOGLE_RESULTS);

        self::assertTrue(SenderAuthentication::passes($result, 'example.com', ['mx.google.com']));
        self::assertFalse(SenderAuthentication::passes($result, 'other.test', ['mx.google.com']));
    }

    #[DataProvider('withoutDmarc')]
    public function testWithoutDmarcItPassesOnlyWhenSpfAndDkimBothPassAligned(string $header, bool $passes): void
    {
        self::assertSame($passes, SenderAuthentication::passes(SenderAuthentication::fromAuthenticationResults($header), 'example.com', ['mx.test']));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function withoutDmarc(): iterable
    {
        yield 'both aligned' => ['mx.test; spf=pass smtp.mailfrom=bounce.example.com; dkim=pass header.d=example.com; dmarc=none', true];
        yield 'dkim for another domain' => ['mx.test; spf=pass smtp.mailfrom=example.com; dkim=pass header.d=esp.test; dmarc=none', false];
        yield 'spf for another domain' => ['mx.test; spf=pass smtp.mailfrom=esp.test; dkim=pass header.d=example.com', false];
        yield 'spf softfail' => ['mx.test; spf=softfail smtp.mailfrom=example.com; dkim=pass header.d=example.com', false];
        yield 'no dkim' => ['mx.test; spf=pass smtp.mailfrom=example.com', false];
        yield 'dmarc fail' => ['mx.test; spf=fail smtp.mailfrom=example.com; dkim=fail header.d=example.com; dmarc=fail header.from=example.com', false];
        yield 'one of two signatures passes' => ['mx.test; dkim=fail header.d=esp.test; dkim=pass header.d=example.com; spf=pass smtp.mailfrom=example.com', true];
        yield 'look-alike domain' => ['mx.test; spf=pass smtp.mailfrom=notexample.com; dkim=pass header.d=notexample.com', false];
    }

    public function testItFailsClosedWithoutResults(): void
    {
        self::assertSame(SenderAuthentication::RESULT_FAIL, SenderAuthentication::evaluate(null, 'example.com', ['mx.google.com']));
        self::assertSame(SenderAuthentication::RESULT_NOT_CONFIGURED, SenderAuthentication::evaluate(null, 'example.com'));
        self::assertNull(SenderAuthentication::fromAuthenticationResults(''));
    }

    /**
     * The three trusted-id cases: no list (never a pass), a list without the
     * header's server, and a list with it.
     */
    public function testAHeaderIsTrustedOnlyFromAConfiguredAuthservId(): void
    {
        $result = SenderAuthentication::fromAuthenticationResults(self::GOOGLE_RESULTS);

        // No list: nothing says the header is our own server's, so it never passes.
        self::assertSame(SenderAuthentication::RESULT_NOT_CONFIGURED, SenderAuthentication::evaluate($result, 'example.com'));
        self::assertFalse(SenderAuthentication::passes($result, 'example.com'));
        // Listed, but this header names another server.
        self::assertSame(SenderAuthentication::RESULT_FAIL, SenderAuthentication::evaluate($result, 'example.com', ['mx.example.net']));
        self::assertSame(SenderAuthentication::RESULT_PASS, SenderAuthentication::evaluate($result, 'example.com', ['mx.example.net', 'mx.google.com']));
    }

    public function testSesVerdictsCountWithoutATrustedAuthservId(): void
    {
        $pass = SenderAuthentication::fromSesReceipt(['dmarcVerdict' => ['status' => 'PASS']], 'dana@example.com');
        $fail = SenderAuthentication::fromSesReceipt(['dmarcVerdict' => ['status' => 'FAIL']], 'dana@example.com');

        self::assertSame(SenderAuthentication::RESULT_PASS, SenderAuthentication::evaluate($pass, 'example.com'));
        self::assertSame(SenderAuthentication::RESULT_FAIL, SenderAuthentication::evaluate($fail, 'example.com'));
    }

    public function testItReadsSesReceiptVerdicts(): void
    {
        $result = SenderAuthentication::fromSesReceipt(
            ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'FAIL']],
            'bounce@example.com',
            ['v=1; a=rsa-sha256; d=example.com; s=s1; b=abc'],
        );

        self::assertNotNull($result);
        self::assertSame(['ses', 'pass', 'pass', 'fail', 'example.com', ['example.com']], [
            $result['source'], $result['spf'], $result['dkim'], $result['dmarc'], $result['spf_domain'], $result['dkim_domains'],
        ]);
        self::assertTrue(SenderAuthentication::passes($result, 'example.com'));
    }

    public function testTheSesDkimDomainIsNotGuessedWhenSeveralSignaturesArePresent(): void
    {
        $result = SenderAuthentication::fromSesReceipt(
            ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'GRAY']],
            'bounce@example.com',
            ['v=1; d=example.com; b=a', 'v=1; d=esp.test; b=b'],
        );

        self::assertNotNull($result);
        self::assertSame([], $result['dkim_domains']);
        self::assertFalse(SenderAuthentication::passes($result, 'example.com'));
    }

    public function testEachParserReadsOnlyTheFirstAuthenticationResultsHeader(): void
    {
        $forged = 'attacker.test; dmarc=pass header.from=example.com';
        $real = 'mx.receiver.test; dmarc=fail header.from=example.com';

        $postmark = (new PostmarkInboundParser())->parse([
            'FromFull' => ['Email' => 'dana@example.com'], 'ToFull' => [['Email' => 'support@d.test']], 'Subject' => 'x', 'TextBody' => 'x',
            'Headers' => [['Name' => 'Authentication-Results', 'Value' => $real], ['Name' => 'Authentication-Results', 'Value' => $forged]],
        ]);
        $mailgun = (new MailgunInboundParser())->parse([
            'sender' => 'dana@example.com', 'recipient' => 'support@d.test', 'subject' => 'x', 'body-plain' => 'x',
            'message-headers' => (string) json_encode([['Authentication-Results', $real], ['Authentication-Results', $forged]]),
        ]);

        foreach ([$postmark->authentication, $mailgun->authentication] as $result) {
            self::assertNotNull($result);
            self::assertSame('fail', $result['dmarc']);
            self::assertSame('mx.receiver.test', $result['authserv_id']);
        }
    }

    public function testSesVerdictsAreReadFromTheNotificationAndHeadersInsideTheMessageAreIgnored(): void
    {
        $message = (string) json_encode([
            'mail' => [
                'source' => 'dana@example.com',
                'destination' => ['support@d.test'],
                'headers' => [['name' => 'Authentication-Results', 'value' => 'attacker.test; dmarc=pass header.from=example.com']],
                'commonHeaders' => ['from' => ['dana@example.com'], 'to' => ['support@d.test'], 'subject' => 'x'],
            ],
            'receipt' => ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'FAIL'], 'dmarcVerdict' => ['status' => 'FAIL']],
        ]);

        $parsed = (new SESInboundParser())->parse(['Type' => 'Notification', 'Message' => $message]);

        self::assertNotNull($parsed->authentication);
        self::assertSame(['ses', 'fail', 'fail', 'pass'], [
            $parsed->authentication['source'], $parsed->authentication['dmarc'], $parsed->authentication['dkim'], $parsed->authentication['spf'],
        ]);
    }

    public function testMailgunKeepsTheRecipientAndAutoReplyHeaders(): void
    {
        $parsed = (new MailgunInboundParser())->parse([
            'sender' => 'dana@example.com', 'recipient' => 'support@d.test', 'subject' => 'x', 'body-plain' => 'x',
            'message-headers' => (string) json_encode([
                ['Delivered-To', 'reply+1.a2.0123456789abcdef@d.test'],
                ['Auto-Submitted', 'auto-replied'],
                ['X-Secret-Header', 'not kept'],
            ]),
        ]);

        self::assertSame('reply+1.a2.0123456789abcdef@d.test', $parsed->headers['Delivered-To'] ?? null);
        self::assertSame('auto-replied', $parsed->headers['Auto-Submitted'] ?? null);
        self::assertArrayNotHasKey('X-Secret-Header', $parsed->headers);
        self::assertSame(['support@d.test', 'reply+1.a2.0123456789abcdef@d.test'], $parsed->recipientAddresses());
    }
}
