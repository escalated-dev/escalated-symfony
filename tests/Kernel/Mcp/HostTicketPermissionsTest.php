<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Mcp;

use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;

final class HostTicketPermissionsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::clientWithSchema([
            'staff_permissions' => true,
            'escalated' => ['user_class' => TestUser::class, 'mcp' => ['enabled' => true]],
        ]);
        $this->agent = $this->agent();
        $this->token = $this->mcpToken($this->agent);
    }

    public function testHostAllowsViewingButDeniesAssignmentThroughMcp(): void
    {
        $ticket = $this->ticket();
        $view = $this->tool('get_ticket', ['reference' => $ticket->getReference()]);
        self::assertFalse($view['isError'] ?? false);
        $result = $this->tool('update_ticket', ['reference' => $ticket->getReference(), 'assign_to_me' => true]);
        self::assertTrue($result['isError'] ?? false);
        self::assertStringContainsString('ticket.assign', $result['content'][0]['text']);
    }

    public function testHostAllowsViewingButDeniesClosingThroughTheApi(): void
    {
        $ticket = $this->ticket(['status' => Ticket::STATUS_OPEN]);
        $token = $this->tokens()->createToken((int) $this->agent->getId(), 'API', ['agent'])['plainTextToken'];
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'];
        $base = '/support/api/v1/tickets';
        $this->client->request('GET', $base, server: $headers);
        self::assertResponseIsSuccessful();
        $this->client->request('POST', $base.'/'.$ticket->getReference().'/status', server: $headers, content: '{"status":"closed"}');
        self::assertResponseStatusCodeSame(403);
        $fresh = static::entityManager()->find(Ticket::class, $ticket->getId());
        self::assertSame(Ticket::STATUS_OPEN, $fresh?->getStatus());
    }
}
