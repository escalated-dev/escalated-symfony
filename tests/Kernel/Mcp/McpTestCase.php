<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Mcp;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Permission;
use Escalated\Symfony\Entity\Role;
use Escalated\Symfony\Entity\RoleUser;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Security\PermissionSeeder;
use Escalated\Symfony\Service\ApiTokenService;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Helpers for the MCP endpoint's kernel tests (docs/mcp.md), as
 * escalated-laravel's tests/Feature/Mcp/helpers.php.
 */
abstract class McpTestCase extends EscalatedWebTestCase
{
    protected const MCP_URL = '/support/api/v1/mcp';

    protected KernelBrowser $client;

    protected TestUser $agent;

    protected string $token;

    /**
     * Boots with MCP on (unless the options say otherwise), an agent and an
     * MCP token for them.
     *
     * @param array<string, mixed> $escalated
     */
    protected function boot(array $escalated = []): void
    {
        $this->client = static::clientWithSchema(['escalated' => array_replace_recursive([
            'user_class' => TestUser::class,
            'mcp' => ['enabled' => true],
        ], $escalated)]);
        $this->agent = $this->agent();
        $this->token = $this->mcpToken($this->agent);
    }

    protected function agent(string $email = 'agent@example.com', array $roles = []): TestUser
    {
        $user = $this->user($email, $roles);
        $em = static::entityManager();
        $em->persist((new AgentProfile())->setUserId((int) $user->getId()));
        $em->flush();

        return $user;
    }

    /**
     * @param list<string> $roles
     */
    protected function user(string $email, array $roles = []): TestUser
    {
        $user = new TestUser($email, $roles);
        $em = static::entityManager();
        $em->persist($user);
        $em->flush();

        return $user;
    }

    /** A token of the kind the connect page makes, for this user. */
    protected function mcpToken(TestUser $user): string
    {
        return $this->tokens()->createToken((int) $user->getId(), McpSettings::TOKEN_NAME_PREFIX.'Test', ['agent'], null, McpSettings::TOKEN_KIND)['plainTextToken'];
    }

    protected function tokens(): ApiTokenService
    {
        $service = static::getContainer()->get(ApiTokenService::class);
        \assert($service instanceof ApiTokenService);

        return $service;
    }

    protected function setting(string $key, string $value): void
    {
        $settings = static::getContainer()->get(SettingsService::class);
        \assert($settings instanceof SettingsService);
        $settings->set($key, $value);
    }

    /**
     * POST one JSON-RPC request to the MCP endpoint.
     *
     * @param array<string, mixed>  $params
     * @param array<string, string> $headers HTTP_* server keys
     */
    protected function rpc(string $method, array $params = [], array $headers = [], int|string|null $id = 1, ?string $token = null): void
    {
        $message = ['jsonrpc' => '2.0'];
        if (null !== $id) {
            $message['id'] = $id;
        }
        $message['method'] = $method;
        if ([] !== $params) {
            $message['params'] = $params;
        }

        $this->raw((string) json_encode($message), $headers, $token ?? $this->token);
    }

    /**
     * POST a raw body.
     *
     * @param array<string, string> $headers HTTP_* server keys
     */
    protected function raw(string $body, array $headers = [], ?string $token = null): void
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream', ...$headers];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }

        $this->client->request('POST', self::MCP_URL, [], [], $server, $body);
    }

    /**
     * Call a tool; returns the JSON-RPC result.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    protected function tool(string $name, array $arguments = []): array
    {
        $this->rpc('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertResponseIsSuccessful();
        $result = $this->json()['result'] ?? null;
        self::assertIsArray($result, (string) $this->client->getResponse()->getContent());

        return $result;
    }

    /**
     * @return list<string>
     */
    protected function toolNames(): array
    {
        $this->rpc('tools/list');
        self::assertResponseIsSuccessful();

        return array_column($this->json()['result']['tools'], 'name');
    }

    /**
     * @return array<string, mixed>
     */
    protected function json(): array
    {
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($decoded, (string) $this->client->getResponse()->getContent());

        return $decoded;
    }

    /**
     * Gives the user a role with exactly these permissions. Roles &
     * permissions must be on (boot with access.roles_permissions).
     *
     * @param list<string> $slugs
     */
    protected function onlyPermissions(TestUser $user, array $slugs): void
    {
        $seeder = static::getContainer()->get(PermissionSeeder::class);
        \assert($seeder instanceof PermissionSeeder);
        $seeder->seed();

        $em = static::entityManager();
        $role = new Role('MCP test', Role::slugFor('MCP test '.uniqid()));
        $role->syncPermissions($em->getRepository(Permission::class)->findBy(['slug' => $slugs]));
        $em->persist($role);
        $em->persist(new RoleUser((int) $user->getId(), $role));
        $em->flush();
    }

    /**
     * @param array<string, mixed> $attributes
     */
    protected function ticket(array $attributes = []): Ticket
    {
        $ticket = (new Ticket())
            ->setSubject($attributes['subject'] ?? 'Printer on fire')
            ->setDescription($attributes['description'] ?? 'It is on fire.')
            ->setStatus($attributes['status'] ?? Ticket::STATUS_OPEN)
            ->setPriority($attributes['priority'] ?? Ticket::PRIORITY_MEDIUM)
            ->setReference($attributes['reference'] ?? 'ESC-'.random_int(10000, 99999));
        if (isset($attributes['guest_name'])) {
            $ticket->setGuestName($attributes['guest_name']);
        }
        if (isset($attributes['guest_email'])) {
            $ticket->setGuestEmail($attributes['guest_email']);
        }
        if (\array_key_exists('assigned_to', $attributes)) {
            $ticket->setAssignedTo($attributes['assigned_to']);
        }
        if (isset($attributes['department'])) {
            $ticket->setDepartment($attributes['department']);
        }

        $em = static::entityManager();
        $em->persist($ticket);
        $em->flush();

        return $ticket;
    }
}
