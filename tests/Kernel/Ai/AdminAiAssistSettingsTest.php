<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Ai;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\AiConnection;
use Escalated\Symfony\Entity\AiRequest;
use Escalated\Symfony\Http\AiHttpClientInterface;
use Escalated\Symfony\Security\RoutePermissions;
use Escalated\Symfony\Service\Ai\AiConnections;
use Escalated\Symfony\Service\Ai\AiSettings;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Admin > Settings > AI assist (docs/ai-assist.md), as escalated-laravel's
 * AdminAiAssistSettingsTest: settings, provider connections, Test
 * connection, Fetch models and the usage log. API keys go in and never come
 * back out.
 */
final class AdminAiAssistSettingsTest extends EscalatedWebTestCase
{
    private const KEY = 'sk-admin-4b3c2d1e0f9a8877';

    private KernelBrowser $client;

    private FakeAiHttpClient $http;

    /**
     * @param array<string, mixed> $escalated
     */
    private function boot(array $escalated = [], ?FakeAiHttpClient $http = null): void
    {
        $this->client = static::clientWithSchema(['escalated' => ['user_class' => TestUser::class] + $escalated]);
        $this->http = $http ?? FakeAiHttpClient::openAi('OK');
        static::getContainer()->set(AiHttpClientInterface::class, $this->http);
        $admin = new TestUser('admin@example.com', ['ROLE_ESCALATED_ADMIN']);
        $em = static::entityManager();
        $em->persist($admin);
        $em->flush();
        $this->client->loginUser($admin);
    }

    public function testRendersThePageWithEverySettingAtItsDefaultAndNoKey(): void
    {
        $this->boot();
        $connection = $this->connection();

        $this->client->request('GET', '/support/admin/settings/ai', server: ['HTTP_X_INERTIA' => 'true', 'HTTP_ACCEPT' => 'text/html, application/xhtml+xml']);

        self::assertResponseIsSuccessful();
        $page = $this->json();
        self::assertSame('Escalated/Admin/Settings/AiAssist', $page['component']);
        self::assertSame([
            'ai_enabled' => false,
            'ai_default_connection_id' => null,
            'ai_feature_suggest_reply' => true,
            'ai_feature_summarize' => true,
            'ai_feature_rewrite' => true,
            'ai_instructions' => '',
            'ai_include_internal_notes' => false,
            'ai_include_customer_email' => false,
            'ai_knowledge_base' => true,
            'ai_max_output_tokens' => 800,
            'ai_temperature' => 0.3,
            'ai_requests_per_minute' => 10,
            'ai_log_content' => false,
        ], $page['props']['settings']);
        self::assertSame([[
            'id' => $connection->getId(),
            'name' => 'OpenAI',
            'driver' => 'openai_compatible',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-test',
            'is_active' => true,
            'api_key_set' => true,
        ]], $page['props']['connections']);
        self::assertSame(['openai_compatible', 'anthropic'], $page['props']['drivers']);
        self::assertSame([], $page['props']['usage']);

        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::KEY, $content);
        self::assertStringNotContainsString((string) $connection->getSealedApiKey(), $content);
    }

    public function testReadsConfigurationAsTheFallbackUntilASettingIsSaved(): void
    {
        $this->boot(['ai' => ['requests_per_minute' => 25, 'instructions' => 'From config']]);
        $settings = $this->settings();

        self::assertSame(25, $settings->get('ai_requests_per_minute'));
        self::assertSame('From config', $settings->get('ai_instructions'));

        $settings->save(['ai_requests_per_minute' => 5]);
        self::assertSame(5, $settings->get('ai_requests_per_minute'));
    }

    public function testSavesSettings(): void
    {
        $this->boot();
        $connection = $this->connection();

        $this->send('POST', '/support/admin/settings/ai', [
            'ai_enabled' => true,
            'ai_default_connection_id' => $connection->getId(),
            'ai_feature_suggest_reply' => true,
            'ai_feature_summarize' => false,
            'ai_feature_rewrite' => true,
            'ai_instructions' => 'Sign off as Support.',
            'ai_include_internal_notes' => true,
            'ai_include_customer_email' => false,
            'ai_knowledge_base' => false,
            'ai_max_output_tokens' => 1200,
            'ai_temperature' => 0.7,
            'ai_requests_per_minute' => 30,
            'ai_log_content' => true,
        ]);
        self::assertResponseRedirects();

        $settings = $this->settings()->all();
        self::assertTrue($settings['ai_enabled']);
        self::assertSame($connection->getId(), $settings['ai_default_connection_id']);
        self::assertFalse($settings['ai_feature_summarize']);
        self::assertSame('Sign off as Support.', $settings['ai_instructions']);
        self::assertTrue($settings['ai_include_internal_notes']);
        self::assertFalse($settings['ai_knowledge_base']);
        self::assertSame(1200, $settings['ai_max_output_tokens']);
        self::assertSame(0.7, $settings['ai_temperature']);
        self::assertSame(30, $settings['ai_requests_per_minute']);
        self::assertTrue($settings['ai_log_content']);
    }

    public function testRefusesToTurnItOnWithoutAnActiveConnectionOrWithAnUnknownDefault(): void
    {
        $this->boot();

        $this->send('POST', '/support/admin/settings/ai', ['ai_enabled' => true]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['ai_enabled' => 'Add an active connection before turning AI assist on.'], $this->json()['errors']);
        $store = static::getContainer()->get(SettingsService::class);
        \assert($store instanceof SettingsService);
        self::assertNull($store->get('ai_enabled'));

        $this->send('POST', '/support/admin/settings/ai', ['ai_default_connection_id' => 999]);
        self::assertSame(['ai_default_connection_id' => 'Choose one of the connections below.'], $this->json()['errors']);

        $this->send('POST', '/support/admin/settings/ai', ['ai_temperature' => 5, 'ai_requests_per_minute' => 0]);
        self::assertSame(['ai_requests_per_minute', 'ai_temperature'], array_keys($this->json()['errors']));
    }

    public function testAddsAConnectionWithTheKeySealedAtRest(): void
    {
        $this->boot();

        $this->send('POST', '/support/admin/settings/ai/connections', [
            'name' => 'OpenRouter',
            'driver' => 'openai_compatible',
            'base_url' => 'https://openrouter.ai/api/v1/',
            'api_key' => self::KEY,
            'model' => 'openai/gpt-test',
        ]);
        self::assertResponseRedirects();

        $connection = $this->onlyConnection();
        self::assertSame('https://openrouter.ai/api/v1', $connection->getBaseUrl());
        self::assertTrue($connection->isActive());
        self::assertSame(self::KEY, $this->connections()->apiKey($connection));
        self::assertStringNotContainsString(self::KEY, (string) $connection->getSealedApiKey());
        self::assertArrayNotHasKey('api_key', $connection->toAdminArray());
    }

    public function testAddsALocalConnectionWithoutAKey(): void
    {
        $this->boot();

        $this->send('POST', '/support/admin/settings/ai/connections', [
            'name' => 'Ollama',
            'driver' => 'openai_compatible',
            'base_url' => 'http://localhost:11434/v1',
            'model' => 'llama3.2',
        ]);
        self::assertResponseRedirects();

        self::assertFalse($this->onlyConnection()->hasApiKey());
    }

    public function testValidatesConnections(): void
    {
        $this->boot();

        $this->send('POST', '/support/admin/settings/ai/connections', [
            'name' => '',
            'driver' => 'gemini_native',
            'base_url' => 'ftp://example.com',
            'model' => '',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['name', 'driver', 'base_url', 'model'], array_keys($this->json()['errors']));
        self::assertSame(0, static::entityManager()->getRepository(AiConnection::class)->count([]));
    }

    public function testKeepsTheStoredKeyWhenTheEditLeavesItBlankOrMaskedAndReplacesOrClearsItOnRequest(): void
    {
        $this->boot();
        $connection = $this->connection();
        $url = '/support/admin/settings/ai/connections/'.$connection->getId();
        $fields = ['name' => 'Renamed', 'driver' => 'openai_compatible', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-new', 'is_active' => true];

        $this->send('PUT', $url, $fields + ['api_key' => '']);
        self::assertResponseRedirects();
        $connection = $this->reload($connection);
        self::assertSame('Renamed', $connection->getName());
        self::assertSame('gpt-new', $connection->getModel());
        self::assertSame(self::KEY, $this->connections()->apiKey($connection));

        $this->send('PUT', $url, $fields + ['api_key' => '********']);
        self::assertSame(self::KEY, $this->connections()->apiKey($this->reload($connection)));

        $this->send('PUT', $url, $fields + ['api_key' => 'sk-new-key']);
        self::assertSame('sk-new-key', $this->connections()->apiKey($this->reload($connection)));

        $this->send('PUT', $url, $fields + ['clear_api_key' => true]);
        self::assertFalse($this->reload($connection)->hasApiKey());
    }

    public function testDeletesAConnectionAndClearsItAsTheDefault(): void
    {
        $this->boot();
        $connection = $this->connection();
        $this->settings()->save(['ai_default_connection_id' => $connection->getId()]);

        $this->send('DELETE', '/support/admin/settings/ai/connections/'.$connection->getId(), []);
        self::assertResponseRedirects();

        self::assertSame(0, static::entityManager()->getRepository(AiConnection::class)->count([]));
        self::assertNull($this->settings()->get('ai_default_connection_id'));
    }

    public function testTestsASavedConnectionWithAOneLinePromptAndNeverReturnsTheKey(): void
    {
        $this->boot([], FakeAiHttpClient::json(['model' => 'gpt-test', 'choices' => [['message' => ['content' => 'OK']]]]));
        $connection = $this->connection();

        $this->send('POST', '/support/admin/settings/ai/test', ['connection_id' => $connection->getId()]);

        self::assertResponseIsSuccessful();
        $body = $this->json();
        self::assertTrue($body['ok']);
        self::assertSame('gpt-test', $body['model']);
        self::assertMatchesRegularExpression('/^Connected\. The model answered in \d+ ms\.$/', $body['message']);
        self::assertStringNotContainsString(self::KEY, (string) $this->client->getResponse()->getContent());
        self::assertSame('Bearer '.self::KEY, $this->http->calls[0]['headers']['Authorization']);
        self::assertStringContainsString('OK', $this->http->lastUserMessage());
        self::assertSame(0, static::entityManager()->getRepository(AiRequest::class)->count([]));
    }

    public function testTestsUnsavedFormValuesUsingTheSavedKeyWhenTheFormLeavesItBlank(): void
    {
        $this->boot([], FakeAiHttpClient::json(['content' => [['type' => 'text', 'text' => 'OK']]]));
        $connection = $this->connection(['name' => 'Anthropic', 'driver' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'model' => 'claude-old']);

        $this->send('POST', '/support/admin/settings/ai/test', [
            'connection_id' => $connection->getId(),
            'driver' => 'anthropic',
            'base_url' => 'https://api.anthropic.com/v1',
            'model' => 'claude-test',
            'api_key' => '',
        ]);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->json()['ok']);
        $call = $this->http->calls[0];
        self::assertSame('https://api.anthropic.com/v1/messages', $call['url']);
        self::assertSame(self::KEY, $call['headers']['x-api-key']);
        self::assertSame('claude-test', $call['body']['model']);
        self::assertSame('claude-old', $this->reload($connection)->getModel());
    }

    public function testReportsTheProviderErrorFromATest(): void
    {
        $this->boot([], FakeAiHttpClient::sequence([[404, ['error' => ['message' => 'The model `gpt-nope` does not exist']]]]));

        $this->send('POST', '/support/admin/settings/ai/test', [
            'driver' => 'openai_compatible',
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-nope',
            'api_key' => 'sk-x',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(['ok' => false, 'message' => 'The provider answered 404: The model `gpt-nope` does not exist'], $this->json());
    }

    public function testFetchesTheModelListFromEitherDriver(): void
    {
        $this->boot([], FakeAiHttpClient::json(
            ['data' => [['id' => 'gpt-b'], ['id' => 'gpt-a'], ['id' => 'gpt-a']]],
            ['data' => [['id' => 'claude-z', 'type' => 'model'], ['id' => 'claude-a', 'type' => 'model']]],
        ));
        $connection = $this->connection();

        $this->send('POST', '/support/admin/settings/ai/models', ['connection_id' => $connection->getId()]);
        self::assertResponseIsSuccessful();
        self::assertSame(['models' => ['gpt-a', 'gpt-b']], $this->json());
        self::assertSame('GET', $this->http->calls[0]['method']);
        self::assertSame('https://api.openai.com/v1/models', $this->http->calls[0]['url']);

        $this->send('POST', '/support/admin/settings/ai/models', ['driver' => 'anthropic', 'base_url' => 'https://api.anthropic.com', 'api_key' => 'sk-ant-x']);
        self::assertResponseIsSuccessful();
        self::assertSame(['models' => ['claude-a', 'claude-z']], $this->json());
        $call = $this->http->calls[1];
        self::assertSame('GET', $call['method']);
        self::assertStringStartsWith('https://api.anthropic.com/v1/models', $call['url']);
        self::assertSame('sk-ant-x', $call['headers']['x-api-key']);
        self::assertSame('2023-06-01', $call['headers']['anthropic-version']);
    }

    public function testAnswers422WhenTheModelListCannotBeFetched(): void
    {
        $this->boot([], FakeAiHttpClient::raw(502, '<html>Bad gateway</html>'));

        $this->send('POST', '/support/admin/settings/ai/models', ['driver' => 'openai_compatible', 'base_url' => 'https://example.test/v1']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['message' => 'The provider answered 502.'], $this->json());
    }

    public function testListsTheLast100RequestsWithoutTheirContent(): void
    {
        $this->boot();
        $connection = $this->connection();
        $agent = new TestUser('agent.smith@example.com');
        $em = static::entityManager();
        $em->persist($agent);
        $em->flush();
        foreach (range(1, 101) as $n) {
            $em->persist((new AiRequest())
                ->setUserId($agent->getId())
                ->setAiConnectionId($connection->getId())
                ->setFeature('summarize')
                ->setModel('gpt-test')
                ->setInputTokens(10)
                ->setOutputTokens(5)
                ->setDurationMs(400)
                ->setStatus(AiRequest::STATUS_SUCCESS)
                ->setSealedPrompt('PROMPT TEXT')
                ->setSealedResponse('RESPONSE TEXT'));
        }
        $em->flush();

        $this->client->request('GET', '/support/admin/settings/ai/usage', server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        $data = $this->json()['data'];
        self::assertCount(100, $data);
        $row = $data[0];
        unset($row['id'], $row['created_at']);
        self::assertSame([
            'agent' => 'agent.smith@example.com', 'feature' => 'summarize', 'connection' => 'OpenAI', 'model' => 'gpt-test',
            'input_tokens' => 10, 'output_tokens' => 5, 'duration_ms' => 400, 'status' => 'success', 'error' => null,
        ], $row);
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('PROMPT TEXT', $content);
        self::assertStringNotContainsString('RESPONSE TEXT', $content);
    }

    public function testKeepsAgentsOutOfTheAdminAiRoutes(): void
    {
        $this->boot();
        $connection = $this->connection();
        $agent = new TestUser('agent@example.com');
        $em = static::entityManager();
        $em->persist($agent);
        $em->flush();
        $em->persist((new AgentProfile())->setUserId($agent->getId()));
        $em->flush();
        $this->client->loginUser($agent);

        foreach ([
            ['GET', '/support/admin/settings/ai', []],
            ['POST', '/support/admin/settings/ai', ['ai_enabled' => true]],
            ['POST', '/support/admin/settings/ai/test', ['connection_id' => $connection->getId()]],
            ['POST', '/support/admin/settings/ai/models', ['connection_id' => $connection->getId()]],
            ['GET', '/support/admin/settings/ai/usage', []],
            ['POST', '/support/admin/settings/ai/connections', ['name' => 'x']],
            ['DELETE', '/support/admin/settings/ai/connections/'.$connection->getId(), []],
        ] as [$method, $uri, $body]) {
            $this->send($method, $uri, $body);
            self::assertResponseStatusCodeSame(403, $method.' '.$uri);
        }

        self::assertSame([], $this->http->calls);
        self::assertNull($this->settings()->get('ai_default_connection_id'));
    }

    public function testTheRoutesNeedTheSettingsPermissions(): void
    {
        self::assertSame(['settings.view'], RoutePermissions::requiredFor('escalated.admin.settings.ai'));
        self::assertSame(['settings.view'], RoutePermissions::requiredFor('escalated.admin.settings.ai.usage'));
        foreach (['update', 'test', 'models', 'connections.store', 'connections.update', 'connections.destroy'] as $name) {
            self::assertSame(['settings.manage'], RoutePermissions::requiredFor('escalated.admin.settings.ai.'.$name), $name);
        }
        self::assertSame(['ticket.view'], RoutePermissions::requiredFor('escalated.agent.tickets.ai.suggest-reply'));
        self::assertSame(['ticket.view'], RoutePermissions::requiredFor('escalated.agent.ai.rewrite'));
    }

    public function testNeverSendsASavedKeyToADifferentServerWithoutTheKeyBeingTypedAgain(): void
    {
        $this->boot();
        $connection = $this->connection();
        $url = '/support/admin/settings/ai/connections/'.$connection->getId();
        $fields = ['name' => 'OpenAI', 'driver' => 'openai_compatible', 'model' => 'gpt-test', 'is_active' => true];

        $this->send('POST', '/support/admin/settings/ai/test', ['connection_id' => $connection->getId(), 'base_url' => 'https://attacker.example/v1']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(['message' => 'Enter the API key again when you change the server it is sent to.'], $this->json());

        $this->send('POST', '/support/admin/settings/ai/models', ['connection_id' => $connection->getId(), 'base_url' => 'https://attacker.example/v1']);
        self::assertResponseStatusCodeSame(422);

        $this->send('PUT', $url, $fields + ['base_url' => 'https://attacker.example/v1']);
        self::assertResponseStatusCodeSame(422);
        self::assertArrayHasKey('api_key', $this->json()['errors']);
        self::assertSame('https://api.openai.com/v1', $this->reload($connection)->getBaseUrl());

        $this->send('PUT', $url, $fields + ['base_url' => 'http://api.openai.com/v1']);
        self::assertResponseStatusCodeSame(422, 'a new scheme is a new server');
        $this->send('PUT', $url, $fields + ['base_url' => 'https://api.openai.com:8443/v1']);
        self::assertResponseStatusCodeSame(422, 'a new port is a new server');

        self::assertSame([], $this->http->calls);

        // A new path on the same server keeps the key, and so does a new key on a new server.
        $this->send('PUT', $url, $fields + ['base_url' => 'https://api.openai.com/v2']);
        self::assertResponseRedirects();
        self::assertSame(self::KEY, $this->connections()->apiKey($this->reload($connection)));

        $this->send('PUT', $url, $fields + ['base_url' => 'https://other.example/v1', 'api_key' => 'sk-other']);
        self::assertResponseRedirects();
        self::assertSame('sk-other', $this->connections()->apiKey($this->reload($connection)));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function connection(array $attributes = []): AiConnection
    {
        $connection = (new AiConnection())
            ->setName($attributes['name'] ?? 'OpenAI')
            ->setDriver($attributes['driver'] ?? AiConnection::DRIVER_OPENAI_COMPATIBLE)
            ->setBaseUrl($attributes['base_url'] ?? 'https://api.openai.com/v1')
            ->setModel($attributes['model'] ?? 'gpt-test')
            ->setIsActive(true);
        $this->connections()->setApiKey($connection, self::KEY);
        $em = static::entityManager();
        $em->persist($connection);
        $em->flush();

        return $connection;
    }

    private function connections(): AiConnections
    {
        $connections = static::getContainer()->get(AiConnections::class);
        \assert($connections instanceof AiConnections);

        return $connections;
    }

    private function settings(): AiSettings
    {
        $settings = static::getContainer()->get(AiSettings::class);
        \assert($settings instanceof AiSettings);

        return $settings;
    }

    private function reload(AiConnection $connection): AiConnection
    {
        $em = static::entityManager();
        $em->clear();
        $fresh = $em->find(AiConnection::class, $connection->getId());
        self::assertNotNull($fresh);

        return $fresh;
    }

    private function onlyConnection(): AiConnection
    {
        $em = static::entityManager();
        $em->clear();
        $all = $em->getRepository(AiConnection::class)->findAll();
        self::assertCount(1, $all);

        return $all[0];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function send(string $method, string $uri, array $body): void
    {
        $this->client->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: (string) json_encode($body));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }
}
