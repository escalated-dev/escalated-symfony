<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Mcp;

use Escalated\Symfony\Entity\Macro;
use Escalated\Symfony\Entity\Ticket;

final class StaffActionsTest extends McpTestCase
{
    public function testDeleteRequiresCurrentAdminRoleAndAdminAbility(): void
    {
        $this->boot();
        $ticket = $this->ticket();
        $url = '/support/api/v1/tickets/'.$ticket->getReference();
        $admin = $this->agent('admin@example.test', ['ROLE_ESCALATED_ADMIN']);
        foreach ([[$admin, ['agent'], 403], [$this->agent, ['agent', 'admin'], 403], [$admin, ['admin'], 200]] as [$user,$abilities,$status]) {
            $token = $this->tokens()->createToken($user->getId(), 'Staff', $abilities)['plainTextToken'];
            $this->client->request('DELETE', $url, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            self::assertResponseStatusCodeSame($status);
        }
    }

    public function testMacroRouteAnswersAsTheStaffContractSays(): void
    {
        $this->boot();
        $ticket = $this->ticket();
        $other = $this->agent('other@example.test');
        $shared = (new Macro())->setName('Raise priority')->setIsShared(true)->setActions([['type' => 'priority', 'value' => 'high']]);
        $private = (new Macro())->setName('Private')->setIsShared(false)->setCreatedBy($other->getId())->setActions([['type' => 'priority', 'value' => 'urgent']]);
        static::entityManager()->persist($shared);
        static::entityManager()->persist($private);
        static::entityManager()->flush();
        $token = $this->tokens()->createToken($this->agent->getId(), 'Staff', ['agent'])['plainTextToken'];
        $url = '/support/api/v1/tickets/'.$ticket->getReference().'/macro';
        foreach ([[['macro_id' => $private->getId()], 404], [['macro_id' => 2147483000], 404], [[], 422], [['macro_id' => 'abc'], 422]] as [$body, $status]) {
            $this->client->jsonRequest('POST', $url, $body, ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            self::assertResponseStatusCodeSame($status, json_encode($body));
        }
        $this->client->jsonRequest('POST', $url, ['macro_id' => $shared->getId()], ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        self::assertSame(['message' => 'Macro "Raise priority" applied.'], json_decode((string) $this->client->getResponse()->getContent(), true));
        $ticket = static::entityManager()->find(Ticket::class, $ticket->getId());
        self::assertSame(Ticket::PRIORITY_HIGH, $ticket->getPriority());
    }

    public function testRestrictedAgentCannotCloseThroughMacroOrWriteNotes(): void
    {
        $this->boot(['access' => ['roles_permissions' => true]]);
        $this->onlyPermissions($this->agent, ['ticket.view', 'ticket.edit', 'macro.view', 'reply.create']);
        $ticket = $this->ticket();
        $macro = (new Macro())->setName('Resolve')->setIsShared(true)->setActions([['type' => 'priority', 'value' => 'high'], ['type' => 'status', 'value' => 'resolved']]);
        static::entityManager()->persist($macro);
        static::entityManager()->flush();
        $token = $this->tokens()->createToken($this->agent->getId(), 'Staff', ['agent'])['plainTextToken'];
        foreach (['reply' => ['body' => 'Private', 'is_internal_note' => true], 'macro' => ['macro_id' => $macro->getId()]] as $method => $body) {
            $this->client->jsonRequest('POST', '/support/api/v1/tickets/'.$ticket->getReference().'/'.$method, $body, ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            self::assertResponseStatusCodeSame(403);
        }
        $ticket = static::entityManager()->find(Ticket::class, $ticket->getId());
        self::assertSame(Ticket::PRIORITY_MEDIUM, $ticket->getPriority());
        self::assertSame(Ticket::STATUS_OPEN, $ticket->getStatus());
    }
}
