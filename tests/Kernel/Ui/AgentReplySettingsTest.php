<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Ui;

use Escalated\Symfony\Mail\InboundEmailSettings;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The agent reply, reopen and quoted-history options on Escalated/Admin/Settings,
 * with the keys and props escalated-laravel sends (supported_settings,
 * agent_replies_notice) so the shared page shows them: stored in the settings
 * table, the bundle configuration as the fallback.
 */
final class AgentReplySettingsTest extends EscalatedWebTestCase
{
    private const KEYS = [...InboundEmailSettings::AGENT_REPLY_KEYS, ...InboundEmailSettings::REPLY_HANDLING_KEYS];

    private KernelBrowser $client;

    /**
     * @param array<string, mixed> $escalated
     */
    private function boot(array $escalated = []): void
    {
        $this->client = static::clientWithSchema(['escalated' => $escalated + [
            'user_class' => TestUser::class,
            'inbound_secret' => 'test-secret',
        ]]);
        $admin = new TestUser('admin@example.com', ['ROLE_ESCALATED_ADMIN']);
        $em = static::getContainer()->get('doctrine')->getManagerForClass(TestUser::class);
        $em->persist($admin);
        $em->flush();
        $this->client->loginUser($admin);
    }

    public function testTheOptionsShowTheConfigurationUntilAnAdminSavesThem(): void
    {
        $this->boot(['inbound_email' => [
            'agent_replies' => ['enabled' => true, 'allowed_domains' => ['Example.com', 'corp.example.net'], 'trusted_authserv_ids' => ['mx.example.com']],
            'reopen_on_reply' => ['requester' => 'resolved_only'],
        ]]);

        $props = $this->props();

        self::assertSame([
            'agent_replies_enabled' => true,
            'agent_replies_require_authentication' => true,
            'agent_replies_allowed_domains' => 'example.com, corp.example.net',
            'agent_replies_notify_on_rejection' => true,
            'agent_replies_trusted_authserv_ids' => 'mx.example.com',
            'reopen_on_requester_reply' => 'resolved_only',
            'reopen_on_agent_reply' => 'never',
            'strip_quoted_requester_replies' => false,
        ], array_intersect_key($props['settings'], array_flip(self::KEYS)));
        self::assertNull($props['agent_replies_notice']);
        foreach (self::KEYS as $key) {
            self::assertContains($key, $props['supported_settings']);
        }
    }

    public function testAdminSettingsRequireProofOfTheBrowserOrigin(): void
    {
        $this->boot();
        $this->client->jsonRequest('POST', '/support/admin/settings', ['strip_quoted_requester_replies' => true], [
            'HTTP_SEC_FETCH_SITE' => '',
            'HTTP_ORIGIN' => '',
            'HTTP_REFERER' => '',
        ]);

        self::assertResponseStatusCodeSame(403);
        self::assertNull(static::getContainer()->get(SettingsService::class)->get('strip_quoted_requester_replies'));
    }

    public function testTheOptionsAreSavedAndTheSavedValuesWinOverTheConfiguration(): void
    {
        $this->boot();

        $this->client->jsonRequest('POST', '/support/admin/settings', [
            'agent_replies_enabled' => true,
            'agent_replies_require_authentication' => false,
            'agent_replies_allowed_domains' => " Example.com;\ncorp.example.net ",
            'agent_replies_notify_on_rejection' => false,
            'agent_replies_trusted_authserv_ids' => 'MX.Example.com,  mx2.example.com',
            'reopen_on_requester_reply' => 'never',
            'reopen_on_agent_reply' => 'resolved_only',
            'strip_quoted_requester_replies' => true,
        ]);
        self::assertResponseRedirects();

        $settings = static::getContainer()->get(SettingsService::class);
        self::assertSame('example.com, corp.example.net', $settings->get('agent_replies_allowed_domains'));
        self::assertSame('mx.example.com, mx2.example.com', $settings->get('agent_replies_trusted_authserv_ids'));
        $inbound = static::getContainer()->get(InboundEmailSettings::class);
        self::assertTrue($inbound->agentRepliesEnabled());
        self::assertFalse($inbound->agentRepliesRequireAuthentication());
        self::assertFalse($inbound->agentRepliesNotifyOnRejection());
        self::assertSame(['example.com', 'corp.example.net'], $inbound->agentRepliesAllowedDomains());
        self::assertSame(['mx.example.com', 'mx2.example.com'], $inbound->trustedAuthservIds());
        self::assertSame('never', $inbound->reopenOnReply('requester'));
        self::assertSame('resolved_only', $inbound->reopenOnReply('agent'));
        self::assertTrue($inbound->stripQuotedRequesterReplies());

        self::assertTrue($this->props()['settings']['agent_replies_enabled']);
    }

    public function testAnUnknownReopenValueOrAMalformedNameIsRefusedAndNothingIsSaved(): void
    {
        $this->boot();

        $this->client->jsonRequest('POST', '/support/admin/settings', [
            'agent_replies_enabled' => true,
            'reopen_on_agent_reply' => 'sometimes',
            'agent_replies_allowed_domains' => 'example.com, not a domain',
            'agent_replies_trusted_authserv_ids' => 'mx.example.com, mx/evil',
        ]);
        self::assertResponseRedirects();

        $errors = $this->client->getRequest()->getSession()->getFlashBag()->peek('errors');
        self::assertSame(['agent_replies_allowed_domains', 'agent_replies_trusted_authserv_ids', 'reopen_on_agent_reply'], self::sortedKeys($errors[0] ?? []));
        $settings = static::getContainer()->get(SettingsService::class);
        foreach (self::KEYS as $key) {
            self::assertNull($settings->get($key), $key);
        }
    }

    public function testWithoutAnInboundSecretTheOptionsAreHiddenWithANote(): void
    {
        $this->boot(['inbound_secret' => '']);

        $props = $this->props();

        self::assertIsString($props['agent_replies_notice']);
        self::assertStringContainsString('escalated.inbound_secret', $props['agent_replies_notice']);
        foreach (self::KEYS as $key) {
            self::assertNotContains($key, $props['supported_settings']);
            self::assertArrayNotHasKey($key, $props['settings']);
        }

        // And are not saved if posted anyway.
        $this->client->jsonRequest('POST', '/support/admin/settings', ['agent_replies_enabled' => true]);
        self::assertNull(static::getContainer()->get(SettingsService::class)->get('agent_replies_enabled'));
    }

    /**
     * @return array<string, mixed>
     */
    private function props(): array
    {
        $this->client->request('GET', '/support/admin/settings');
        self::assertResponseIsSuccessful();
        $page = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($page);
        self::assertSame('Escalated/Admin/Settings', $page['component']);

        return $page['props'];
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return list<string>
     */
    private static function sortedKeys(array $map): array
    {
        $keys = array_keys($map);
        sort($keys);

        return $keys;
    }
}
