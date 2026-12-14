<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Mcp;

final class BrowserExtensionTest extends McpTestCase
{
    private const API = '/support/api/v1';
    private const PAGE = '/support/agent/connect-extension';
    private const CONNECTIONS = '/support/agent/browser-extensions';
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const URI = 'https://'.self::ID.'.chromiumapp.org/';
    private const VERIFIER = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
    private const DATA = ['redirect_uri' => self::URI, 'state' => 'request', 'code_challenge_method' => 'S256', 'code_challenge' => 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM'];

    public function testPublicDiscoveryAndConsent(): void
    {
        $this->boot();
        $this->client->request('GET', self::API.'/meta', server: ['HTTP_AUTHORIZATION' => 'Bearer unknown']);
        self::assertResponseIsSuccessful();
        $meta = $this->json();
        self::assertSame('symfony', $meta['backend']);
        self::assertSame('http://localhost'.self::PAGE, $meta['connect_url']);
        self::assertArrayNotHasKey('backend_version', $meta);
        self::assertStringContainsString('Authorization', (string) $this->client->getResponse()->headers->get('Vary'));
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $this->client->loginUser($this->agent);
        self::assertSame(self::URI.'?error=access_denied&state=request', $this->decide('deny'));
    }

    public function testCallbackBeforeLoginAndExplicitStaffConsent(): void
    {
        $this->boot();
        foreach (["\n", 'other', '?next'] as $suffix) {
            $this->client->request('GET', self::PAGE.'?redirect_uri='.rawurlencode(self::URI.$suffix));
            self::assertResponseStatusCodeSame(400);
            self::assertFalse($this->client->getResponse()->headers->has('Location'));
            self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        }
        $this->client->request('GET', self::PAGE.'?'.http_build_query(self::DATA));
        self::assertResponseStatusCodeSame(302);
        $this->client->loginUser($this->user('customer@example.com'));
        $this->client->request('GET', self::PAGE.'?'.http_build_query(self::DATA));
        self::assertResponseStatusCodeSame(403);
        $this->client->loginUser($this->agent);
        $this->client->jsonRequest('POST', self::PAGE.'/approve', self::DATA);
        self::assertResponseStatusCodeSame(403);
    }

    public function testSingleUseCodeAndReplayRevocation(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);
        $code = $this->approve();
        $this->exchange($code, null);
        self::assertResponseStatusCodeSame(422);
        $this->exchange($code);
        self::assertResponseStatusCodeSame(200);
        $plain = $this->json()['token'];
        $row = $this->tokens()->findByPlainText($plain);
        self::assertSame('browser_extension', $row?->getKind());
        $this->client->request('GET', self::CONNECTIONS, server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'text/html']);
        self::assertResponseIsSuccessful();
        $page = $this->json();
        self::assertSame('Escalated/Agent/BrowserExtensions', $page['component']);
        self::assertSame(self::ID, $page['props']['tokens'][0]['extension_id']);
        $this->client->loginUser($this->agent('other-agent@example.com'));
        $this->client->jsonRequest('DELETE', self::CONNECTIONS.'/'.$row->getId(), [], ['HTTP_X_XSRF_TOKEN' => $this->csrf()]);
        self::assertResponseStatusCodeSame(404);
        $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
        self::assertNull($this->tokens()->findByPlainText($plain));
    }

    public function testVerifierFailureConsumesAndClientCanDisconnect(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);
        $code = $this->approve();
        $this->exchange($code, str_repeat('z', 43));
        self::assertResponseStatusCodeSame(400);
        $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
        $this->exchange($this->approve());
        self::assertResponseIsSuccessful();
        $plain = $this->json()['token'];
        $this->client->request('GET', self::API.'/meta', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$plain]);
        self::assertArrayHasKey('backend_version', $this->json());
        $this->client->request('POST', self::API.'/auth/revoke', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$plain]);
        self::assertResponseStatusCodeSame(204);
        $this->client->request('POST', self::API.'/auth/revoke', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$plain]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testExpiredCodeAndMismatchedCallbackFailIdentically(): void
    {
        $this->boot();
        $this->client->loginUser($this->agent);
        $code = $this->approve();
        $em = static::entityManager();
        $record = $em->find(\Escalated\Symfony\Entity\ExtensionCode::class, hash('sha256', $code));
        self::assertNotNull($record);
        $record->expiresAt = new \DateTimeImmutable('-1 second');
        $em->flush();
        $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(['message' => 'Invalid or expired code.'], $this->json());
        $code = $this->approve();
        $this->client->jsonRequest('POST', self::API.'/auth/exchange', [
            'code' => $code, 'code_verifier' => self::VERIFIER, 'redirect_uri' => self::URI.'changed',
        ]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(['message' => 'Invalid or expired code.'], $this->json());
        $this->exchange($code);
        self::assertResponseStatusCodeSame(400);
    }

    public function testRateLimitIsPerIp(): void
    {
        $this->boot();
        for ($i = 0; $i < 11; ++$i) {
            $this->client->jsonRequest('POST', self::API.'/auth/exchange', [], ['REMOTE_ADDR' => '192.0.2.77']);
            self::assertResponseStatusCodeSame($i < 10 ? 422 : 429);
        }
        self::assertResponseHasHeader('Retry-After');
        $this->client->jsonRequest('POST', self::API.'/auth/exchange', [], ['REMOTE_ADDR' => '192.0.2.78']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testHeadlessModeDoesNotOfferConsent(): void
    {
        $this->boot(['ui_enabled' => false]);
        $this->client->request('GET', self::API.'/meta');
        self::assertResponseIsSuccessful();
        self::assertNull($this->json()['connect_url']);
        self::assertNotContains('auth.exchange', $this->json()['features']);
        $this->exchange('unknown');
        self::assertResponseStatusCodeSame(404);
    }

    private function exchange(string $code, ?string $verifier = self::VERIFIER): void
    {
        $this->client->jsonRequest('POST', self::API.'/auth/exchange', ['code' => $code, 'code_verifier' => $verifier, 'redirect_uri' => self::URI]);
    }

    private function approve(): string
    {
        $url = $this->decide('approve');
        self::assertStringStartsWith(self::URI.'?code=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        self::assertSame('request', $params['state']);

        return $params['code'];
    }

    private function csrf(): string
    {
        return (string) $this->client->getCookieJar()->get('XSRF-TOKEN')?->getValue();
    }

    private function decide(string $decision): string
    {
        $data = self::DATA + ['client_name' => str_repeat('x', 79)];
        $this->client->request('GET', self::PAGE.'?'.http_build_query($data), server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'text/html']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        $page = $this->json();
        self::assertSame('Escalated/Agent/ConnectExtension', $page['component']);
        self::assertSame(self::ID, $page['props']['extension_id']);
        self::assertSame(str_repeat('x', 64), $page['props']['client_name']);
        self::assertNotEmpty($this->csrf());
        $this->client->jsonRequest('POST', self::PAGE.'/'.$decision, $data, ['HTTP_X_XSRF_TOKEN' => $this->csrf(), 'HTTP_X_INERTIA' => 'true']);
        self::assertResponseStatusCodeSame(409);

        return (string) $this->client->getResponse()->headers->get('X-Inertia-Location');
    }
}
