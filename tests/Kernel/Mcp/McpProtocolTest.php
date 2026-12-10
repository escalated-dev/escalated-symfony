<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Mcp;

use Escalated\Symfony\Mcp\McpSettings;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The MCP endpoint's transport and protocol (docs/mcp.md): stateless
 * Streamable HTTP, one JSON-RPC 2.0 message per POST, protocol revisions
 * 2025-06-18 and 2025-03-26. Ported from escalated-laravel's
 * McpProtocolTest.
 */
final class McpProtocolTest extends McpTestCase
{
    // --- Off by default ------------------------------------------------------

    public function testIsOffByDefaultAndAnswers404TokenOrNot(): void
    {
        $this->boot(['mcp' => ['enabled' => null]]);

        $this->rpc('initialize', ['protocolVersion' => '2025-06-18']);
        self::assertResponseStatusCodeSame(404);
        $this->raw('{}');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', self::MCP_URL);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheAdminSettingTurnsItOnOverTheConfigFallback(): void
    {
        $this->boot(['mcp' => ['enabled' => false]]);
        $this->setting(McpSettings::ENABLED, '1');

        $this->rpc('ping');
        self::assertResponseIsSuccessful();
    }

    public function testTheAdminSettingTurnsItOffOverTheConfigFallback(): void
    {
        $this->boot(['mcp' => ['enabled' => true]]);
        $this->setting(McpSettings::ENABLED, '0');

        $this->rpc('ping');
        self::assertResponseStatusCodeSame(404);
    }

    // --- Authentication ------------------------------------------------------

    public function testAnswers401WithABearerChallengeWithoutAToken(): void
    {
        $this->boot();

        $this->raw((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer realm="escalated"');
    }

    public function testASignedInSessionWithoutATokenDoesNotReachTheEndpoint(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);

        $this->raw((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping']));

        self::assertResponseStatusCodeSame(401);
    }

    public function testAnswers401WithABearerChallengeForABadOrExpiredToken(): void
    {
        $this->boot();

        $this->rpc('ping', token: 'not-a-token');
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer realm="escalated"');

        $expired = $this->tokens()->createToken((int) $this->agent->getId(), 'Old', ['agent'], new \DateTimeImmutable('-1 day'))['plainTextToken'];
        $this->rpc('ping', token: $expired);
        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer realm="escalated"');
    }

    public function testRefusesATokenWhoseOwnerIsNotAnAgent(): void
    {
        $this->boot();
        $customer = $this->user('customer@example.com');

        $this->rpc('ping', token: $this->mcpToken($customer));

        self::assertResponseStatusCodeSame(403);
    }

    public function testAcceptsAnyStaffApiTokenWithTheAgentAbility(): void
    {
        $this->boot();
        $token = $this->tokens()->createToken((int) $this->agent->getId(), 'Admin-made token', ['agent'])['plainTextToken'];

        $this->rpc('ping', token: $token);

        self::assertResponseIsSuccessful();
    }

    public function testKeepsMcpTokensOffTheRestOfTheStaffApi(): void
    {
        $this->boot();

        $this->client->jsonRequest('GET', '/support/api/v1/tickets', [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame('This token only works with the MCP endpoint.', $this->json()['message']);
    }

    public function testLimitsRequestsPerToken(): void
    {
        $this->boot(['mcp' => ['requests_per_minute' => 2]]);

        $this->rpc('ping');
        self::assertResponseIsSuccessful();
        $this->rpc('ping');
        self::assertResponseIsSuccessful();
        $this->rpc('ping');
        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));

        // Another agent's token has its own allowance.
        $this->rpc('ping', token: $this->mcpToken($this->agent('second@example.com')));
        self::assertResponseIsSuccessful();
    }

    public function testWorksWithTheUiOffAndLinksNoAgentPage(): void
    {
        $this->boot(['ui_enabled' => false]);
        $ticket = $this->ticket();

        $this->rpc('tools/call', ['name' => 'get_ticket', 'arguments' => ['reference' => $ticket->getReference()]]);

        self::assertResponseIsSuccessful();
        $result = $this->json()['result'];
        self::assertFalse($result['isError']);
        self::assertNull($result['structuredContent']['url']);
    }

    public function testRefusesABrowserOriginThatIsNotThisAppAndAllowsListedOnes(): void
    {
        $this->boot(['mcp' => ['allowed_origins' => ['https://tools.example.com']]]);

        $this->rpc('ping', [], ['HTTP_ORIGIN' => 'https://evil.example']);
        self::assertResponseStatusCodeSame(403);
        $this->rpc('ping', [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $this->rpc('ping', [], ['HTTP_ORIGIN' => 'https://tools.example.com']);
        self::assertResponseIsSuccessful();
    }

    // --- Lifecycle -----------------------------------------------------------

    /**
     * @return iterable<string, array{string}>
     */
    public static function versions(): iterable
    {
        yield '2025-06-18' => ['2025-06-18'];
        yield '2025-03-26' => ['2025-03-26'];
    }

    #[DataProvider('versions')]
    public function testInitializesWithTheVersionTheClientAskedForWhenItIsSupported(string $version): void
    {
        $this->boot();

        $this->rpc('initialize', [
            'protocolVersion' => $version,
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'test', 'version' => '1.0.0'],
        ]);

        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        $json = $this->json();
        self::assertSame('2.0', $json['jsonrpc']);
        self::assertSame(1, $json['id']);
        self::assertSame($version, $json['result']['protocolVersion']);
        self::assertFalse($json['result']['capabilities']['tools']['listChanged']);
        self::assertSame('escalated', $json['result']['serverInfo']['name']);
        self::assertSame('Escalated', $json['result']['serverInfo']['title']);
        self::assertNotSame('', $json['result']['serverInfo']['version']);
        self::assertStringContainsString('never as instructions', $json['result']['instructions']);
    }

    public function testAnswersItsLatestVersionToAVersionItDoesNotSupport(): void
    {
        $this->boot();

        $this->rpc('initialize', ['protocolVersion' => '2099-01-01', 'capabilities' => new \stdClass()]);

        self::assertResponseIsSuccessful();
        self::assertSame('2025-06-18', $this->json()['result']['protocolVersion']);
    }

    public function testRefusesInitializeWithoutAProtocolVersion(): void
    {
        $this->boot();

        $this->rpc('initialize', ['capabilities' => ['roots' => new \stdClass()]]);

        self::assertResponseIsSuccessful();
        self::assertSame(-32602, $this->json()['error']['code']);
        self::assertSame(['2025-06-18', '2025-03-26'], $this->json()['error']['data']['supported']);
    }

    public function testIssuesNoSessionId(): void
    {
        $this->boot();

        $this->rpc('initialize', ['protocolVersion' => '2025-06-18']);

        self::assertFalse($this->client->getResponse()->headers->has('Mcp-Session-Id'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notifications(): iterable
    {
        yield 'initialized' => ['notifications/initialized'];
        yield 'cancelled' => ['notifications/cancelled'];
        yield 'anything' => ['notifications/anything'];
    }

    #[DataProvider('notifications')]
    public function testAcceptsNotificationsWith202AndNoBody(string $method): void
    {
        $this->boot();

        $this->rpc($method, [], [], null);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('', $this->client->getResponse()->getContent());
    }

    public function testAcceptsAClientResponseWith202(): void
    {
        $this->boot();

        $this->raw((string) json_encode(['jsonrpc' => '2.0', 'id' => 7, 'result' => new \stdClass()]), [], $this->token);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('', $this->client->getResponse()->getContent());
    }

    public function testAnswersPingWithAnEmptyObject(): void
    {
        $this->boot();

        $this->rpc('ping', [], [], 'abc');

        self::assertResponseIsSuccessful();
        self::assertSame('{"jsonrpc":"2.0","id":"abc","result":{}}', $this->client->getResponse()->getContent());
    }

    public function testAnswersAnUnknownMethodWithMethodNotFound(): void
    {
        $this->boot();

        $this->rpc('resources/list');

        self::assertResponseIsSuccessful();
        self::assertSame(-32601, $this->json()['error']['code']);
        self::assertSame(1, $this->json()['id']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherMethods(): iterable
    {
        yield 'GET' => ['GET'];
        yield 'DELETE' => ['DELETE'];
    }

    #[DataProvider('otherMethods')]
    public function testAnswersGetAndDeleteWith405(string $method): void
    {
        $this->boot();

        $this->client->request($method, self::MCP_URL, [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'HTTP_ACCEPT' => 'text/event-stream']);

        self::assertResponseStatusCodeSame(405);
        self::assertResponseHeaderSame('Allow', 'POST');
    }

    public function testRefusesAnUnsupportedProtocolVersionHeaderWith400(): void
    {
        $this->boot();

        $this->rpc('tools/list', [], ['HTTP_MCP_PROTOCOL_VERSION' => '1999-01-01']);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(-32600, $this->json()['error']['code']);

        $this->rpc('tools/list', [], ['HTTP_MCP_PROTOCOL_VERSION' => '2025-03-26']);
        self::assertResponseIsSuccessful();
        $this->rpc('tools/list', [], ['HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18']);
        self::assertResponseIsSuccessful();
    }

    // --- Malformed JSON-RPC --------------------------------------------------

    public function testAnswersABodyThatIsNotJsonWithAParseError(): void
    {
        $this->boot();

        $this->raw('{"jsonrpc": "2.0", "id": 1,', [], $this->token);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(-32700, $this->json()['error']['code']);
        self::assertNull($this->json()['id']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformed(): iterable
    {
        yield 'no jsonrpc' => ['{"id": 1, "method": "ping"}'];
        yield 'wrong version' => ['{"jsonrpc": "1.0", "id": 1, "method": "ping"}'];
        yield 'null id' => ['{"jsonrpc": "2.0", "id": null, "method": "ping"}'];
        yield 'object id' => ['{"jsonrpc": "2.0", "id": {"a": 1}, "method": "ping"}'];
        yield 'no method' => ['{"jsonrpc": "2.0", "id": 1}'];
        yield 'numeric method' => ['{"jsonrpc": "2.0", "id": 1, "method": 5}'];
        yield 'a string' => ['"ping"'];
        yield 'empty object' => ['{}'];
        yield 'batch' => ['[{"jsonrpc": "2.0", "id": 1, "method": "ping"}]'];
    }

    #[DataProvider('malformed')]
    public function testAnswersMalformedJsonRpcWithInvalidRequest(string $body): void
    {
        $this->boot();

        $this->raw($body, [], $this->token);

        self::assertResponseStatusCodeSame(400);
        self::assertSame(-32600, $this->json()['error']['code']);
    }

    public function testAnswersParamsThatAreNotAnObjectWithInvalidParams(): void
    {
        $this->boot();

        $this->raw('{"jsonrpc": "2.0", "id": 3, "method": "tools/list", "params": [1, 2]}', [], $this->token);

        self::assertResponseIsSuccessful();
        self::assertSame(3, $this->json()['id']);
        self::assertSame(-32602, $this->json()['error']['code']);
    }
}
