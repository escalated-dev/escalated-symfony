<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Mail\InboundEmailSettings;
use Escalated\Symfony\Service\SettingsService;
use PHPUnit\Framework\TestCase;

/**
 * The reply-by-email options: a saved admin setting wins, the bundle
 * configuration is the fallback, and the defaults keep today's behaviour.
 */
final class InboundEmailSettingsTest extends TestCase
{
    /**
     * @param array<string, string> $stored
     * @param array<string, mixed>  $config
     */
    private function settings(array $stored = [], array $config = []): InboundEmailSettings
    {
        $store = $this->createMock(SettingsService::class);
        $store->method('get')->willReturnCallback(static fn (string $key): ?string => $stored[$key] ?? null);

        return new InboundEmailSettings($store, $config);
    }

    public function testTheDefaultsChangeNothing(): void
    {
        $settings = $this->settings();

        self::assertFalse($settings->agentRepliesEnabled());
        self::assertTrue($settings->agentRepliesRequireAuthentication());
        self::assertTrue($settings->agentRepliesNotifyOnRejection());
        self::assertSame([], $settings->agentRepliesAllowedDomains());
        self::assertSame([], $settings->trustedAuthservIds());
        self::assertSame('always', $settings->reopenOnReply('requester'));
        self::assertSame('never', $settings->reopenOnReply('agent'));
        self::assertFalse($settings->stripQuotedRequesterReplies());
        self::assertFalse($settings->replyMarkerEnabled());
    }

    public function testTheConfigurationIsTheFallback(): void
    {
        $settings = $this->settings(config: [
            'agent_replies' => ['enabled' => true, 'require_authentication' => false, 'allowed_domains' => ['Example.com', '@corp.example.net.'], 'trusted_authserv_ids' => ['MX.Example.com']],
            'reopen_on_reply' => ['requester' => 'resolved_only', 'agent' => 'always'],
            'strip_quoted_requester_replies' => true,
        ]);

        self::assertTrue($settings->agentRepliesEnabled());
        self::assertFalse($settings->agentRepliesRequireAuthentication());
        self::assertSame(['example.com', 'corp.example.net'], $settings->agentRepliesAllowedDomains());
        self::assertSame(['mx.example.com'], $settings->trustedAuthservIds());
        self::assertSame('resolved_only', $settings->reopenOnReply('requester'));
        self::assertSame('always', $settings->reopenOnReply('agent'));
        self::assertTrue($settings->stripQuotedRequesterReplies());
        self::assertTrue($settings->replyMarkerEnabled());
    }

    public function testASavedSettingWinsOverTheConfiguration(): void
    {
        $settings = $this->settings([
            'agent_replies_enabled' => '1',
            'agent_replies_notify_on_rejection' => '0',
            'agent_replies_allowed_domains' => 'example.com, corp.example.net',
            'agent_replies_trusted_authserv_ids' => '',
            'reopen_on_requester_reply' => 'never',
            'reopen_on_agent_reply' => 'resolved_only',
        ], [
            'agent_replies' => ['enabled' => false, 'allowed_domains' => ['other.test'], 'trusted_authserv_ids' => ['mx.other.test']],
            'reopen_on_reply' => ['requester' => 'always', 'agent' => 'never'],
        ]);

        self::assertTrue($settings->agentRepliesEnabled());
        self::assertFalse($settings->agentRepliesNotifyOnRejection());
        self::assertSame(['example.com', 'corp.example.net'], $settings->agentRepliesAllowedDomains());
        // Cleared on the page: no header is trusted, whatever the configuration says.
        self::assertSame([], $settings->trustedAuthservIds());
        self::assertSame('never', $settings->reopenOnReply('requester'));
        self::assertSame('resolved_only', $settings->reopenOnReply('agent'));
    }

    public function testAnUnknownReopenValueFallsBack(): void
    {
        self::assertSame('always', $this->settings(['reopen_on_requester_reply' => 'sometimes'])->reopenOnReply('requester'));
        self::assertSame('never', $this->settings(config: ['reopen_on_reply' => ['agent' => 'sometimes']])->reopenOnReply('agent'));
    }

    public function testWithoutTheSettingsTableTheConfigurationDecides(): void
    {
        $store = $this->createMock(SettingsService::class);
        $store->method('get')->willThrowException(new \RuntimeException('no such table'));

        self::assertTrue((new InboundEmailSettings($store, ['agent_replies' => ['enabled' => true]]))->agentRepliesEnabled());
    }

    public function testDomainsAreParsedFromTextOrAList(): void
    {
        self::assertSame(['example.com', 'corp.example.net'], InboundEmailSettings::parseDomains(" Example.com;\ncorp.example.net, example.com "));
        self::assertSame(['example.com'], InboundEmailSettings::parseDomains(['@Example.com.', '']));
        self::assertSame([], InboundEmailSettings::parseDomains(null));
    }
}
