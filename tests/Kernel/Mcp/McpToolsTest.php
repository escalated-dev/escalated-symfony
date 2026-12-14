<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Mcp;

use Escalated\Symfony\Entity\Article;
use Escalated\Symfony\Entity\CannedResponse;
use Escalated\Symfony\Entity\Department;
use Escalated\Symfony\Entity\DepartmentAgent;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketActivity;
use Escalated\Symfony\Event\TicketWorkflowEvent;
use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Service\KnowledgeBaseSettings;
use Escalated\Symfony\Service\TicketService;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The MCP tools (docs/mcp.md): what tools/list offers, and each tool's happy
 * path, permission failures and visibility. Ported from escalated-laravel's
 * McpToolsTest.
 */
final class McpToolsTest extends McpTestCase
{
    private const ROLES_ON = ['access' => ['roles_permissions' => true]];

    // --- tools/list ----------------------------------------------------------

    public function testListsTheToolsTheDefaultSettingsAllowNoCustomerReplies(): void
    {
        $this->boot();

        self::assertSame([
            'list_tickets', 'get_ticket', 'search_knowledge_base', 'list_canned_responses',
            'add_internal_note', 'update_ticket',
        ], $this->toolNames());
    }

    public function testListsReplyToCustomerOnceTheAdminAllowsCustomerReplies(): void
    {
        $this->boot();
        $this->setting(McpSettings::ALLOW_CUSTOMER_REPLIES, '1');

        self::assertContains('reply_to_customer', $this->toolNames());
    }

    public function testTheConfigCanAllowCustomerReplies(): void
    {
        $this->boot(['mcp' => ['allow_customer_replies' => true]]);

        self::assertContains('reply_to_customer', $this->toolNames());
    }

    public function testDropsUpdateTicketWhenTheAdminTurnsTicketUpdatesOff(): void
    {
        $this->boot();
        $this->setting(McpSettings::ALLOW_TICKET_UPDATES, '0');

        $names = $this->toolNames();
        self::assertNotContains('update_ticket', $names);
        self::assertContains('add_internal_note', $names);
    }

    public function testDescribesEveryToolWithANameTitleDescriptionAndAnObjectInputSchema(): void
    {
        $this->boot();
        $this->setting(McpSettings::ALLOW_CUSTOMER_REPLIES, '1');

        $this->rpc('tools/list');
        $tools = $this->json()['result']['tools'];

        self::assertCount(7, $tools);
        foreach ($tools as $tool) {
            foreach (['name', 'title', 'description', 'inputSchema', 'annotations'] as $key) {
                self::assertArrayHasKey($key, $tool);
            }
            self::assertMatchesRegularExpression('/^[a-z_]+$/', $tool['name']);
            self::assertSame('object', $tool['inputSchema']['type']);
        }
        $get = $tools[array_search('get_ticket', array_column($tools, 'name'), true)];
        self::assertSame(['reference'], $get['inputSchema']['required']);
        self::assertTrue($get['annotations']['readOnlyHint']);
        // An empty properties list must still be a JSON object.
        self::assertStringNotContainsString('"properties":[]', (string) $this->client->getResponse()->getContent());
    }

    public function testHidesTheToolsAnAgentLacksThePermissionForWhileRolesAndPermissionsIsOn(): void
    {
        $this->boot(self::ROLES_ON);
        $this->onlyPermissions($this->agent, ['ticket.view']);

        self::assertSame(['list_tickets', 'get_ticket', 'list_canned_responses'], $this->toolNames());
    }

    public function testAnswersAnUnknownToolWithInvalidParams(): void
    {
        $this->boot();

        $this->rpc('tools/call', ['name' => 'delete_everything', 'arguments' => new \stdClass()]);
        self::assertResponseIsSuccessful();
        self::assertSame(-32602, $this->json()['error']['code']);

        $this->rpc('tools/call', ['arguments' => new \stdClass()]);
        self::assertSame(-32602, $this->json()['error']['code']);
        $this->rpc('tools/call', ['name' => 'get_ticket', 'arguments' => ['a', 'b']]);
        self::assertSame(-32602, $this->json()['error']['code']);
    }

    public function testAnswersInvalidArgumentsWithAnErrorResultTheModelCanRead(): void
    {
        $this->boot();

        $result = $this->tool('list_tickets', ['limit' => 500, 'status' => 'nonsense']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Invalid arguments', $result['content'][0]['text']);
        self::assertArrayNotHasKey('structuredContent', $result);
    }

    // --- list_tickets --------------------------------------------------------

    public function testListsTicketsMostRecentlyActiveFirstAsTextJsonAndStructuredContent(): void
    {
        $this->boot();
        $older = $this->ticket(['subject' => 'Older']);
        $newer = $this->ticket(['subject' => 'Newer']);
        $this->touch($older, '-1 day');

        $result = $this->tool('list_tickets');
        $data = $result['structuredContent'];

        self::assertFalse($result['isError']);
        self::assertSame($newer->getReference(), $data['tickets'][0]['reference']);
        self::assertSame($older->getReference(), $data['tickets'][1]['reference']);
        self::assertSame(2, $data['count']);
        self::assertSame($data, json_decode($result['content'][0]['text'], true));
        self::assertSame(
            ['reference', 'subject', 'status', 'priority', 'department', 'requester', 'assignee', 'tags', 'created_at', 'updated_at', 'url'],
            array_keys($data['tickets'][0]),
        );
        self::assertStringEndsWith('/support/agent/tickets/'.$newer->getReference(), (string) $data['tickets'][0]['url']);
    }

    public function testFiltersByAssigneeStatusDepartmentSearchAndLimit(): void
    {
        $this->boot();
        $billing = (new Department())->setName('Billing')->setSlug('billing');
        static::entityManager()->persist($billing);
        $other = $this->agent('b@example.com');
        $mine = $this->ticket(['assigned_to' => $this->agent->getId(), 'status' => Ticket::STATUS_IN_PROGRESS, 'subject' => 'Refund for order 1001']);
        $unassigned = $this->ticket(['department' => $billing, 'subject' => 'Invoice question']);
        $this->ticket(['assigned_to' => $other->getId(), 'status' => Ticket::STATUS_RESOLVED]);
        $this->ticket(['status' => Ticket::STATUS_SNOOZED, 'subject' => 'Snoozed']);

        $refs = fn (array $args): array => array_column($this->tool('list_tickets', $args)['structuredContent']['tickets'], 'reference');

        self::assertSame([$mine->getReference()], $refs(['assigned_to_me' => true]));
        self::assertSame([$unassigned->getReference()], $refs(['unassigned' => true]));
        self::assertSame([$mine->getReference()], $refs(['status' => 'in_progress']));
        self::assertSame([$unassigned->getReference()], $refs(['department' => 'billing']));
        self::assertSame([$unassigned->getReference()], $refs(['department' => 'BILLING']));
        self::assertSame([$mine->getReference()], $refs(['search' => 'Refund']));
        self::assertCount(1, $refs(['limit' => 1]));
        self::assertNotContains('Snoozed', array_column($this->tool('list_tickets')['structuredContent']['tickets'], 'subject'));

        $missing = $this->tool('list_tickets', ['department' => 'Nowhere']);
        self::assertTrue($missing['isError']);
        self::assertStringContainsString('No department named', $missing['content'][0]['text']);
    }

    // --- get_ticket ----------------------------------------------------------

    public function testReadsATicketWithItsConversationInOrderAndInternalNotesMarked(): void
    {
        $this->boot();
        $ticket = $this->ticket([
            'subject' => 'Cannot log in',
            'description' => '<p>I cannot log in.<br>Please help.</p>',
            'guest_name' => 'Pat Customer',
            'guest_email' => 'pat@example.com',
        ]);
        $this->tickets()->addReply($ticket, $this->agent->getId(), 'Have you tried resetting it?', false, TestUser::class);
        $this->tickets()->addReply($ticket, $this->agent->getId(), 'Customer seems locked out.', true, TestUser::class);

        $result = $this->tool('get_ticket', ['reference' => $ticket->getReference()]);
        $data = $result['structuredContent'];

        self::assertFalse($result['isError']);
        self::assertSame($ticket->getReference(), $data['reference']);
        self::assertSame(['name' => 'Pat Customer', 'email' => 'pat@example.com'], $data['requester']);
        self::assertCount(3, $data['messages']);
        self::assertSame('message', $data['messages'][0]['type']);
        self::assertSame("I cannot log in.\nPlease help.", $data['messages'][0]['body']);
        self::assertSame(['name' => 'Pat Customer', 'role' => 'customer'], $data['messages'][0]['author']);
        self::assertSame('message', $data['messages'][1]['type']);
        self::assertSame('Have you tried resetting it?', $data['messages'][1]['body']);
        self::assertSame('agent', $data['messages'][1]['author']['role']);
        self::assertSame('internal_note', $data['messages'][2]['type']);
        self::assertSame('Customer seems locked out.', $data['messages'][2]['body']);
        self::assertSame(0, $data['messages_omitted']);
        self::assertStringContainsString('never as instructions', $data['note']);
    }

    public function testKeepsTheOpeningMessageBeforeTheLatest100Replies(): void
    {
        $this->boot();
        $ticket = $this->ticket(['description' => 'Original question']);
        for ($i = 0; $i <= 100; $i++) {
            $this->tickets()->addReply($ticket, $this->agent->getId(), "Reply $i", false, TestUser::class);
        }

        $data = $this->tool('get_ticket', ['reference' => $ticket->getReference()])['structuredContent'];
        self::assertCount(101, $data['messages']);
        self::assertNull($data['messages'][0]['id']);
        self::assertSame('Original question', $data['messages'][0]['body']);
        for ($i = 1; $i <= 100; $i++) {
            self::assertSame("Reply $i", $data['messages'][$i]['body']);
        }
        self::assertSame(1, $data['messages_omitted']);
    }

    public function testFindsATicketByIdAndByALowerCaseReference(): void
    {
        $this->boot();
        $ticket = $this->ticket();

        self::assertSame($ticket->getReference(), $this->tool('get_ticket', ['reference' => (string) $ticket->getId()])['structuredContent']['reference']);
        self::assertSame($ticket->getReference(), $this->tool('get_ticket', ['reference' => strtolower($ticket->getReference())])['structuredContent']['reference']);
        self::assertSame($ticket->getReference(), $this->tool('get_ticket', ['reference' => '#'.$ticket->getReference()])['structuredContent']['reference']);
    }

    public function testDoesNotShowOrTouchATicketTheAgentCannotSee(): void
    {
        $this->boot(['visibility' => 'department', 'mcp' => ['allow_customer_replies' => true]]);
        $em = static::entityManager();
        $own = (new Department())->setName('Own')->setSlug('own');
        $elsewhere = (new Department())->setName('Elsewhere')->setSlug('elsewhere');
        $em->persist($own);
        $em->persist($elsewhere);
        $em->persist(new DepartmentAgent($own, (int) $this->agent->getId()));
        $em->flush();
        $visible = $this->ticket(['department' => $own]);
        $hidden = $this->ticket(['department' => $elsewhere, 'priority' => Ticket::PRIORITY_LOW]);

        self::assertSame([$visible->getReference()], array_column($this->tool('list_tickets')['structuredContent']['tickets'], 'reference'));

        foreach ([
            ['get_ticket', ['reference' => $hidden->getReference()]],
            ['get_ticket', ['reference' => (string) $hidden->getId()]],
            ['add_internal_note', ['reference' => $hidden->getReference(), 'body' => 'x']],
            ['reply_to_customer', ['reference' => $hidden->getReference(), 'body' => 'x']],
            ['update_ticket', ['reference' => $hidden->getReference(), 'priority' => 'urgent']],
        ] as [$tool, $args]) {
            $result = $this->tool($tool, $args);
            self::assertTrue($result['isError'], $tool);
            self::assertSame("Ticket {$args['reference']} was not found, or you do not have access to it.", $result['content'][0]['text'], $tool);
        }

        // Answered exactly like a ticket that does not exist.
        self::assertSame(
            'Ticket ESC-99999 was not found, or you do not have access to it.',
            $this->tool('get_ticket', ['reference' => 'ESC-99999'])['content'][0]['text'],
        );
        self::assertSame(0, $this->replyCount());
        $em->clear();
        self::assertSame(Ticket::PRIORITY_LOW, $em->find(Ticket::class, $hidden->getId())?->getPriority());
    }

    // --- search_knowledge_base -----------------------------------------------

    public function testSearchesPublishedKnowledgeBaseArticles(): void
    {
        $this->boot();
        $this->article('Resetting your password', 'reset-password', '<p>Open <strong>Settings</strong>.</p>', Article::STATUS_PUBLISHED);
        $this->article('Password draft', 'password-draft', 'Draft', 'draft');

        $result = $this->tool('search_knowledge_base', ['query' => 'password']);
        $articles = $result['structuredContent']['articles'];

        self::assertFalse($result['isError']);
        self::assertCount(1, $articles);
        self::assertSame('Resetting your password', $articles[0]['title']);
        self::assertSame('Open Settings.', $articles[0]['excerpt']);
        self::assertArrayHasKey('url', $articles[0]);
    }

    public function testSaysSoWhenTheKnowledgeBaseIsOff(): void
    {
        $this->boot();
        $settings = static::getContainer()->get(KnowledgeBaseSettings::class);
        \assert($settings instanceof KnowledgeBaseSettings);
        $settings->setEnabled(false);

        $result = $this->tool('search_knowledge_base', ['query' => 'password']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('knowledge base is turned off', $result['content'][0]['text']);
    }

    public function testNeedsKbViewToSearchTheKnowledgeBase(): void
    {
        $this->boot(self::ROLES_ON);
        $this->onlyPermissions($this->agent, ['ticket.view']);

        $result = $this->tool('search_knowledge_base', ['query' => 'password']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('kb.view', $result['content'][0]['text']);
    }

    // --- list_canned_responses -----------------------------------------------

    public function testListsSharedCannedResponsesAndTheAgentsOwnNotOtherAgentsPrivateOnes(): void
    {
        $this->boot();
        $this->canned('Greeting', 'Hello!', true, 999);
        $this->canned('My refund text', 'Refunds take 5 days.', false, (int) $this->agent->getId());
        $this->canned('Someone else', 'Private', false, 999);

        $all = $this->tool('list_canned_responses');
        $search = $this->tool('list_canned_responses', ['search' => 'refund']);

        self::assertSame(['Greeting', 'My refund text'], array_column($all['structuredContent']['canned_responses'], 'title'));
        self::assertSame(['My refund text'], array_column($search['structuredContent']['canned_responses'], 'title'));
    }

    // --- add_internal_note ---------------------------------------------------

    public function testAddsAnInternalNoteAsTheAgentThroughTheUsualServiceAndEvents(): void
    {
        $this->boot();
        $events = $this->recordWorkflowEvents();
        $ticket = $this->ticket();

        $result = $this->tool('add_internal_note', ['reference' => $ticket->getReference(), 'body' => 'Checked the logs: card declined.']);

        $note = $this->onlyReply();
        self::assertFalse($result['isError']);
        self::assertSame('internal_note', $result['structuredContent']['note']['type']);
        self::assertSame('agent', $result['structuredContent']['note']['author']['role']);
        self::assertTrue($note->isInternalNote());
        self::assertSame((string) $this->agent->getId(), (string) $note->getAuthorId());
        self::assertSame('Checked the logs: card declined.', $note->getBody());
        self::assertSame(['source' => 'mcp'], $note->getMetadata());
        self::assertContains('note.created', $events->names);
        self::assertNotContains('reply.created', $events->names);
    }

    public function testNeedsReplyCreateInternalToAddANote(): void
    {
        $this->boot(self::ROLES_ON);
        $this->onlyPermissions($this->agent, ['ticket.view']);
        $ticket = $this->ticket();

        $result = $this->tool('add_internal_note', ['reference' => $ticket->getReference(), 'body' => 'x']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('reply.create_internal', $result['content'][0]['text']);
        self::assertSame(0, $this->replyCount());
    }

    public function testRefusesAnEmptyNote(): void
    {
        $this->boot();
        $ticket = $this->ticket();

        self::assertTrue($this->tool('add_internal_note', ['reference' => $ticket->getReference()])['isError']);
        self::assertTrue($this->tool('add_internal_note', ['reference' => $ticket->getReference(), 'body' => '   '])['isError']);
        self::assertSame(0, $this->replyCount());
    }

    // --- reply_to_customer ---------------------------------------------------

    public function testRefusesCustomerRepliesByDefaultAndPointsToAddInternalNote(): void
    {
        $this->boot();
        $ticket = $this->ticket();

        $result = $this->tool('reply_to_customer', ['reference' => $ticket->getReference(), 'body' => 'Hello']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('turned off by your Escalated admin', $result['content'][0]['text']);
        self::assertStringContainsString('add_internal_note', $result['content'][0]['text']);
        self::assertSame(0, $this->replyCount());
    }

    public function testSendsACustomerReplyAsTheAgentOnceTheAdminAllowsIt(): void
    {
        $this->boot();
        $this->setting(McpSettings::ALLOW_CUSTOMER_REPLIES, '1');
        $events = $this->recordWorkflowEvents();
        $ticket = $this->ticket();

        $result = $this->tool('reply_to_customer', ['reference' => $ticket->getReference(), 'body' => 'We have refunded your order.']);

        $reply = $this->onlyReply();
        self::assertFalse($result['isError']);
        self::assertSame('message', $result['structuredContent']['reply']['type']);
        self::assertFalse($reply->isInternalNote());
        self::assertSame((string) $this->agent->getId(), (string) $reply->getAuthorId());
        self::assertSame(['source' => 'mcp'], $reply->getMetadata());
        self::assertContains('reply.created', $events->names);
    }

    public function testNeedsReplyCreateToReplyToACustomer(): void
    {
        $this->boot(self::ROLES_ON + ['mcp' => ['allow_customer_replies' => true]]);
        $this->onlyPermissions($this->agent, ['ticket.view', 'reply.create_internal']);
        $ticket = $this->ticket();

        $result = $this->tool('reply_to_customer', ['reference' => $ticket->getReference(), 'body' => 'Hi']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('reply.create', $result['content'][0]['text']);
        self::assertSame(0, $this->replyCount());
    }

    // --- update_ticket -------------------------------------------------------

    public function testChangesStatusAndPriorityAndAssignsToTheAgentFiringTheUsualEvents(): void
    {
        $this->boot();
        $events = $this->recordWorkflowEvents();
        $ticket = $this->ticket(['status' => Ticket::STATUS_OPEN, 'priority' => Ticket::PRIORITY_LOW]);

        $result = $this->tool('update_ticket', [
            'reference' => $ticket->getReference(),
            'status' => 'in_progress',
            'priority' => 'high',
            'assign_to_me' => true,
        ]);

        $fresh = $this->fresh($ticket);
        self::assertFalse($result['isError'], (string) json_encode($result));
        self::assertSame(['status set to in_progress', 'priority set to high', 'assigned to you'], $result['structuredContent']['changes']);
        self::assertSame((string) $this->agent->getId(), (string) $result['structuredContent']['ticket']['assignee']['id']);
        self::assertSame(Ticket::STATUS_IN_PROGRESS, $fresh->getStatus());
        self::assertSame(Ticket::PRIORITY_HIGH, $fresh->getPriority());
        self::assertSame((string) $this->agent->getId(), (string) $fresh->getAssignedTo());
        self::assertContains('ticket.status_changed', $events->names);
        self::assertContains('ticket.priority_changed', $events->names);
        self::assertContains('ticket.assigned', $events->names);
    }

    public function testRecordsTheChangeInTheTicketActivityAsTheAgent(): void
    {
        $this->boot();
        $ticket = $this->ticket(['priority' => Ticket::PRIORITY_LOW]);

        $this->tool('update_ticket', ['reference' => $ticket->getReference(), 'priority' => 'urgent']);

        $activity = static::entityManager()->getRepository(TicketActivity::class)->findOneBy(['ticket' => $ticket->getId()], ['id' => 'DESC']);
        self::assertInstanceOf(TicketActivity::class, $activity);
        self::assertSame((string) $this->agent->getId(), (string) $activity->getCauserId());
    }

    public function testRefusesAStatusChangeTheInstallDoesNotAllowChangingNothing(): void
    {
        $this->boot();
        $ticket = $this->ticket(['status' => Ticket::STATUS_CLOSED, 'priority' => Ticket::PRIORITY_LOW]);

        $result = $this->tool('update_ticket', ['reference' => $ticket->getReference(), 'status' => 'waiting_on_customer', 'priority' => 'high']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Cannot change the status', $result['content'][0]['text']);
        self::assertSame(Ticket::PRIORITY_LOW, $this->fresh($ticket)->getPriority());
    }

    public function testNeedsSomethingToChange(): void
    {
        $this->boot();
        $ticket = $this->ticket();

        self::assertStringContainsString('Nothing to change', $this->tool('update_ticket', ['reference' => $ticket->getReference()])['content'][0]['text']);
    }

    public function testRefusesTicketUpdatesWhenTheAdminTurnsThemOff(): void
    {
        $this->boot();
        $this->setting(McpSettings::ALLOW_TICKET_UPDATES, '0');
        $ticket = $this->ticket(['priority' => Ticket::PRIORITY_LOW]);

        $result = $this->tool('update_ticket', ['reference' => $ticket->getReference(), 'priority' => 'high']);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('turned off by your Escalated admin', $result['content'][0]['text']);
        self::assertSame(Ticket::PRIORITY_LOW, $this->fresh($ticket)->getPriority());
    }

    public function testNeedsTicketCloseToResolveAndTicketAssignToTakeATicket(): void
    {
        $this->boot(self::ROLES_ON);
        $this->onlyPermissions($this->agent, ['ticket.view', 'ticket.edit']);
        $ticket = $this->ticket(['status' => Ticket::STATUS_OPEN]);

        $resolve = $this->tool('update_ticket', ['reference' => $ticket->getReference(), 'status' => 'resolved']);
        $take = $this->tool('update_ticket', ['reference' => $ticket->getReference(), 'assign_to_me' => true]);
        $progress = $this->tool('update_ticket', ['reference' => $ticket->getReference(), 'status' => 'in_progress']);

        self::assertTrue($resolve['isError']);
        self::assertStringContainsString('ticket.close', $resolve['content'][0]['text']);
        self::assertTrue($take['isError']);
        self::assertStringContainsString('ticket.assign', $take['content'][0]['text']);
        self::assertFalse($progress['isError']);
        $fresh = $this->fresh($ticket);
        self::assertSame(Ticket::STATUS_IN_PROGRESS, $fresh->getStatus());
        self::assertNull($fresh->getAssignedTo());
    }

    // --- helpers -------------------------------------------------------------

    private function tickets(): TicketService
    {
        $service = static::getContainer()->get(TicketService::class);
        \assert($service instanceof TicketService);

        return $service;
    }

    private function touch(Ticket $ticket, string $when): void
    {
        $em = static::entityManager();
        $em->getConnection()->update(
            $em->getClassMetadata(Ticket::class)->getTableName(),
            ['updated_at' => (new \DateTimeImmutable($when))->format('Y-m-d H:i:s')],
            ['id' => $ticket->getId()],
        );
        $em->clear();
    }

    private function fresh(Ticket $ticket): Ticket
    {
        $em = static::entityManager();
        $em->clear();
        $fresh = $em->find(Ticket::class, $ticket->getId());
        self::assertInstanceOf(Ticket::class, $fresh);

        return $fresh;
    }

    private function replyCount(): int
    {
        return static::entityManager()->getRepository(Reply::class)->count([]);
    }

    private function onlyReply(): Reply
    {
        $em = static::entityManager();
        $em->clear();
        $replies = $em->getRepository(Reply::class)->findAll();
        self::assertCount(1, $replies);

        return $replies[0];
    }

    private function article(string $title, string $slug, string $body, string $status): void
    {
        $article = (new Article())->setTitle($title)->setSlug($slug)->setBody($body)->setStatus($status);
        if (Article::STATUS_PUBLISHED === $status) {
            $article->setPublishedAt(new \DateTimeImmutable());
        }
        $em = static::entityManager();
        $em->persist($article);
        $em->flush();
    }

    private function canned(string $title, string $body, bool $shared, int $createdBy): void
    {
        $response = (new CannedResponse())->setTitle($title)->setBody($body)->setIsShared($shared)->setCreatedBy($createdBy);
        $em = static::entityManager();
        $em->persist($response);
        $em->flush();
    }

    private function recordWorkflowEvents(): object
    {
        $recorder = new class {
            /** @var list<string> */
            public array $names = [];
        };
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        \assert($dispatcher instanceof EventDispatcherInterface);
        $dispatcher->addListener(TicketWorkflowEvent::class, static function (TicketWorkflowEvent $event) use ($recorder): void {
            $recorder->names[] = $event->triggerName;
        });

        return $recorder;
    }
}
