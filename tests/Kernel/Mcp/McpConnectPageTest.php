<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Mcp;

use Escalated\Symfony\Entity\ApiToken;
use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Service\ApiTokenService;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The agent's "Connect an AI assistant" page and Admin > Settings > MCP
 * (docs/mcp.md). Ported from escalated-laravel's McpConnectPageTest.
 */
final class McpConnectPageTest extends McpTestCase
{
    private const PAGE_URL = '/support/agent/ai-assistants';
    private const TOKENS_URL = '/support/agent/ai-assistants/tokens';
    private const SETTINGS_URL = '/support/admin/settings/mcp';
    private const SHARED = ['errors', 'auth', 'current_user', 'flash', 'escalated', 'plugin_ui', 'page'];

    // --- Off (the default) ---------------------------------------------------

    public function testAnswers404OnEveryAgentRouteWhileMcpIsOff(): void
    {
        $this->boot(['mcp' => ['enabled' => null]]);
        $token = $this->tokens()->createToken((int) $this->agent->getId(), 'MCP: Old', ['agent'], null, McpSettings::TOKEN_KIND)['token'];
        $this->client->loginUser($this->agent);

        $this->client->request('GET', self::PAGE_URL);
        self::assertResponseStatusCodeSame(404);
        $this->send('POST', self::TOKENS_URL, ['name' => 'Laptop']);
        self::assertResponseStatusCodeSame(404);
        $this->send('DELETE', self::TOKENS_URL.'/'.$token->getId());
        self::assertResponseStatusCodeSame(404);

        self::assertSame(2, $this->mcpTokenCount());
    }

    public function testSharesNoConnectPageLinkWhileMcpIsOff(): void
    {
        $this->boot(['mcp' => ['enabled' => null]]);
        $this->client->loginUser($this->agent);

        $this->visit('/support/agent/tickets');

        self::assertArrayNotHasKey('mcp_connect_url', $this->shared());
    }

    // --- On ------------------------------------------------------------------

    public function testSharesTheConnectPageLinkWithAgentsOnlyWhileMcpIsOn(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);

        $this->visit('/support/agent/tickets');
        self::assertSame(self::PAGE_URL, $this->shared()['mcp_connect_url']);

        $this->client->loginUser($this->user('customer@example.com'));
        $this->visit('/support/customer/tickets');
        self::assertArrayNotHasKey('mcp_connect_url', $this->shared());
    }

    public function testRendersTheConnectPageWithTheEndpointTheAgentsMcpTokensAndWhatAssistantsMayDo(): void
    {
        $this->boot();
        // The token boot() made for this agent, and three that must not show.
        $this->tokens()->createToken((int) $this->agent->getId(), 'Admin-made', ['agent']);
        $this->tokens()->createToken((int) $this->agent('b@example.com')->getId(), 'MCP: Theirs', ['agent'], null, McpSettings::TOKEN_KIND);
        $mine = $this->onlyMcpTokenOf($this->agent);
        $this->client->loginUser($this->agent);

        $page = $this->visit(self::PAGE_URL);

        self::assertSame('Escalated/Agent/ConnectAiAssistant', $page['component']);
        $props = $page['props'];
        self::assertSame('http://localhost/support/api/v1/mcp', $props['mcp_url']);
        self::assertSame(self::TOKENS_URL, $props['create_url']);
        self::assertSame(self::TOKENS_URL.'/__ID__', $props['revoke_url_template']);
        self::assertSame(['allow_customer_replies' => false, 'allow_ticket_updates' => true], $props['settings']);
        self::assertCount(1, $props['tokens']);
        self::assertSame($mine->getId(), $props['tokens'][0]['id']);
        self::assertSame('Test', $props['tokens'][0]['name']);
        self::assertNull($props['tokens'][0]['last_used_at']);
        self::assertArrayNotHasKey('token', $props['tokens'][0]);
    }

    public function testCreatesATokenOnceAnAgentMcpTokenShownInTheAnswerAndNeverAgain(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);

        $this->send('POST', self::TOKENS_URL, ['name' => '  Claude Code on my laptop ']);

        self::assertResponseStatusCodeSame(201);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $json = $this->json();
        self::assertSame('Claude Code on my laptop', $json['token']['name']);
        self::assertSame('http://localhost/support/api/v1/mcp', $json['mcp_url']);
        $plain = $json['plain_text_token'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plain);

        static::entityManager()->clear();
        $token = static::entityManager()->find(ApiToken::class, $json['token']['id']);
        self::assertInstanceOf(ApiToken::class, $token);
        self::assertSame('MCP: Claude Code on my laptop', $token->getName());
        self::assertSame(McpSettings::TOKEN_KIND, $token->getKind());
        self::assertSame(['agent'], $token->getAbilities());
        self::assertNull($token->getExpiresAt());
        self::assertSame(ApiTokenService::hash($plain), $token->getToken());
        self::assertSame((string) $this->agent->getId(), (string) $token->getUserId());

        // It works on the MCP endpoint as this agent.
        $this->client->restart();
        $this->rpc('ping', token: $plain);
        self::assertResponseIsSuccessful();

        // The page lists it without the secret.
        $this->client->loginUser($this->agent);
        $tokens = $this->visit(self::PAGE_URL)['props']['tokens'];
        self::assertCount(2, $tokens);
        foreach ($tokens as $listed) {
            self::assertArrayNotHasKey('token', $listed);
            self::assertArrayNotHasKey('plain_text_token', $listed);
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function badNames(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'too long' => [str_repeat('x', 65)];
        yield 'an array' => [['x']];
        yield 'null' => [null];
    }

    #[DataProvider('badNames')]
    public function testNeedsANameForANewToken(mixed $name): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);

        $this->send('POST', self::TOKENS_URL, ['name' => $name]);

        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('name', $this->json()['errors']);
        self::assertSame(1, $this->mcpTokenCount());
    }

    public function testRevokesTheAgentsOwnMcpTokenAndNoOther(): void
    {
        $this->boot();
        $mine = $this->onlyMcpTokenOf($this->agent);
        $other = $this->agent('b@example.com');
        $this->mcpToken($other);
        $theirs = $this->onlyMcpTokenOf($other);
        $notMcp = $this->tokens()->createToken((int) $this->agent->getId(), 'Admin-made', ['agent'])['token'];
        $this->client->loginUser($this->agent);

        $this->send('DELETE', self::TOKENS_URL.'/'.$theirs->getId());
        self::assertResponseStatusCodeSame(404);
        $this->send('DELETE', self::TOKENS_URL.'/'.$notMcp->getId());
        self::assertResponseStatusCodeSame(404);
        $this->send('DELETE', self::TOKENS_URL.'/'.$mine->getId());
        self::assertResponseIsSuccessful();
        self::assertSame('Token revoked.', $this->json()['message']);

        $em = static::entityManager();
        $em->clear();
        self::assertNull($em->find(ApiToken::class, $mine->getId()));
        self::assertNotNull($em->find(ApiToken::class, $theirs->getId()));
        self::assertNotNull($em->find(ApiToken::class, $notMcp->getId()));

        // A revoked token no longer reaches the endpoint.
        $this->client->restart();
        $this->rpc('ping');
        self::assertResponseStatusCodeSame(401);
    }

    public function testRefusesTheConnectPageToAUserWithoutAgentAccess(): void
    {
        $this->boot();
        $this->client->loginUser($this->user('customer@example.com'));

        $this->client->request('GET', self::PAGE_URL);

        self::assertResponseStatusCodeSame(403);
    }

    // --- Admin > Settings > MCP ----------------------------------------------

    public function testShowsTheMcpSettingsWithTheirDefaults(): void
    {
        $this->boot(['mcp' => ['enabled' => null]]);
        $this->client->loginUser($this->admin());

        $page = $this->visit(self::SETTINGS_URL);

        self::assertSame('Escalated/Admin/Settings/Mcp', $page['component']);
        self::assertSame([
            'mcp_enabled' => false,
            'mcp_allow_customer_replies' => false,
            'mcp_allow_ticket_updates' => true,
        ], $page['props']['settings']);
        self::assertSame('http://localhost/support/api/v1/mcp', $page['props']['mcp_url']);
        self::assertSame(self::PAGE_URL, $page['props']['connect_url']);
        self::assertSame(self::SETTINGS_URL, $page['props']['update_url']);
    }

    public function testSavesTheMcpSettingsToTheSettingsStore(): void
    {
        $this->boot(['mcp' => ['enabled' => null]]);
        $this->client->loginUser($this->admin());

        $this->client->request('POST', self::SETTINGS_URL, [
            'mcp_enabled' => '1',
            'mcp_allow_customer_replies' => '1',
            'mcp_allow_ticket_updates' => '0',
        ]);

        self::assertResponseRedirects();
        self::assertSame('1', $this->settingsStore()->get(McpSettings::ENABLED));
        self::assertSame('1', $this->settingsStore()->get(McpSettings::ALLOW_CUSTOMER_REPLIES));
        self::assertSame('0', $this->settingsStore()->get(McpSettings::ALLOW_TICKET_UPDATES));
    }

    public function testValidatesTheMcpSettings(): void
    {
        $this->boot(['mcp' => ['enabled' => null]]);
        $this->client->loginUser($this->admin());

        $this->send('POST', self::SETTINGS_URL, ['mcp_enabled' => 'maybe']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(
            ['mcp_enabled', 'mcp_allow_customer_replies', 'mcp_allow_ticket_updates'],
            array_keys($this->json()['errors']),
        );
        self::assertNull($this->settingsStore()->get(McpSettings::ENABLED));
    }

    public function testKeepsTheMcpSettingsFromAgents(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);

        $this->client->request('GET', self::SETTINGS_URL);
        self::assertResponseStatusCodeSame(403);
        $this->send('POST', self::SETTINGS_URL, ['mcp_enabled' => true]);
        self::assertResponseStatusCodeSame(403);
    }

    public function testLinksTheMcpSettingsPageFromTheMainSettingsPage(): void
    {
        $this->boot();
        $this->client->loginUser($this->admin());

        $page = $this->visit('/support/admin/settings');

        self::assertSame('Escalated/Admin/Settings', $page['component']);
        self::assertSame('mcp', $page['props']['setting_pages'][0]['key']);
        self::assertSame(self::SETTINGS_URL, $page['props']['setting_pages'][0]['url']);
    }

    public function testSendsBothPagesExactlyThePropsTheirComponentsDeclare(): void
    {
        $this->boot();
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__, 2).'/Fixtures/escalated-pages.json'), true, flags: \JSON_THROW_ON_ERROR);
        $sent = function (string $url, TestUser $user): array {
            $this->client->loginUser($user);
            $keys = array_values(array_diff(array_keys($this->visit($url)['props']), self::SHARED));
            sort($keys);

            return $keys;
        };

        self::assertSame($manifest['props']['Escalated/Agent/ConnectAiAssistant']['props'], $sent(self::PAGE_URL, $this->agent));
        self::assertSame($manifest['props']['Escalated/Admin/Settings/Mcp']['props'], $sent(self::SETTINGS_URL, $this->admin()));
    }

    // --- helpers -------------------------------------------------------------

    private function admin(): TestUser
    {
        return $this->agent('admin@example.com', ['ROLE_ESCALATED_ADMIN']);
    }

    /**
     * @return array<string, mixed>
     */
    private function visit(string $uri): array
    {
        $this->client->request('GET', $uri, server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml']);
        self::assertResponseIsSuccessful($uri);
        $page = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($page);

        return $page;
    }

    /**
     * @return array<string, mixed>
     */
    private function shared(): array
    {
        $shared = $this->client->getRequest()->attributes->get('_escalated_shared');
        self::assertIsArray($shared);

        return $shared;
    }

    private function send(string $method, string $uri, array $body = []): void
    {
        $this->client->request($method, $uri, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: (string) json_encode($body));
    }

    private function settingsStore(): SettingsService
    {
        $settings = static::getContainer()->get(SettingsService::class);
        \assert($settings instanceof SettingsService);

        return $settings;
    }

    private function mcpTokenCount(): int
    {
        return static::entityManager()->getRepository(ApiToken::class)->count(['kind' => McpSettings::TOKEN_KIND]);
    }

    private function onlyMcpTokenOf(TestUser $user): ApiToken
    {
        $tokens = static::entityManager()->getRepository(ApiToken::class)->findBy(['userId' => (string) $user->getId(), 'kind' => McpSettings::TOKEN_KIND]);
        self::assertCount(1, $tokens);

        return $tokens[0];
    }
}
