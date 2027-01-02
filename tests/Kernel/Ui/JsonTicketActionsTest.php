<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Ui;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\SideConversation;
use Escalated\Symfony\Entity\SideConversationReply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketLink;
use Escalated\Symfony\Entity\TicketSubjectLink;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/** The shared pages send JSON, as Inertia does; older forms send form fields. */
final class JsonTicketActionsTest extends EscalatedWebTestCase
{
    private KernelBrowser $client;
    private int $replyId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = static::clientWithSchema(['escalated' => ['user_class' => TestUser::class, 'ticket_subjects' => ['types' => ['order']]]]);
        $em = static::entityManager();
        $admin = new TestUser('admin@example.com', ['ROLE_ESCALATED_ADMIN']);
        $em->persist($admin);
        $em->flush();
        $em->persist((new AgentProfile())->setUserId((int) $admin->getId()));
        $ticket = (new Ticket())->setReference('ESC-1')->setSubject('First');
        $em->persist($ticket);
        $em->persist((new Ticket())->setReference('ESC-2')->setSubject('Second'));
        $reply = (new Reply())->setTicket($ticket)->setBody('Another problem');
        $em->persist($reply);
        $em->flush();
        $this->replyId = (int) $reply->getId();
        $this->client->loginUser($admin);
    }

    /** @return iterable<string, array{string}> */
    public static function senders(): iterable
    {
        yield 'JSON' => ['jsonRequest'];
        yield 'a form' => ['request'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('senders')]
    public function testLinksSplitsAndSideConversationsReadTheBody(string $send): void
    {
        $em = static::entityManager();

        $this->client->$send('POST', '/support/admin/tickets/ESC-1/links', ['target_reference' => 'ESC-2', 'link_type' => 'related']);
        self::assertSame(1, $em->getRepository(TicketLink::class)->count([]));

        $this->client->$send('POST', '/support/admin/tickets/ESC-1/side-conversations', ['subject' => 'Parts', 'channel' => 'internal', 'body' => 'In stock?']);
        $conversation = $em->getRepository(SideConversation::class)->findOneBy([]);
        self::assertSame('Parts', $conversation?->getSubject());
        $this->client->$send('POST', '/support/admin/tickets/ESC-1/side-conversations/'.$conversation->getId().'/reply', ['body' => 'Yes.']);
        self::assertNotNull($em->getRepository(SideConversationReply::class)->findOneBy(['body' => 'Yes.']));

        $this->client->$send('POST', '/support/agent/tickets/ESC-1/split', ['reply_id' => $this->replyId, 'subject' => 'Split off']);
        self::assertResponseRedirects();
        self::assertNotNull($em->getRepository(Ticket::class)->findOneBy(['subject' => 'Split off']));
    }

    public function testNumbersInJsonAreReadAsText(): void
    {
        $em = static::entityManager();

        $this->client->jsonRequest('POST', '/support/agent/tickets/ESC-1/split', ['reply_id' => $this->replyId, 'subject' => 123]);
        self::assertResponseRedirects();
        self::assertNotNull($em->getRepository(Ticket::class)->findOneBy(['subject' => '123']));

        $this->client->jsonRequest('POST', '/support/agent/tickets/ESC-1/subjects', ['type' => 'order', 'id' => 5, 'role' => 7]);
        self::assertResponseRedirects();
        self::assertSame('7', $em->getRepository(TicketSubjectLink::class)->findOneBy(['subjectId' => '5'])?->getRole());

        $this->client->jsonRequest('POST', '/support/agent/tickets/ESC-1/subjects', ['type' => 'order', 'id' => 6]);
        self::assertNull($em->getRepository(TicketSubjectLink::class)->findOneBy(['subjectId' => '6'])?->getRole());
    }

    public function testIdsThatAreNotIdsAreRefused(): void
    {
        $em = static::entityManager();
        foreach ([true, $this->replyId + 0.9, (string) ($this->replyId + 0.9), 0, 'first', 99999999999, null] as $id) {
            $this->client->jsonRequest('POST', '/support/agent/tickets/ESC-1/split', ['reply_id' => $id]);
            self::assertResponseStatusCodeSame(422, (string) json_encode($id));
        }
        $this->client->jsonRequest('POST', '/support/agent/tickets/ESC-1/split', ['reply_id' => $this->replyId, 'subject' => str_repeat('a', 256)]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(2, $em->getRepository(Ticket::class)->count([]));

        $this->client->jsonRequest('POST', '/support/agent/tickets/ESC-1/subjects', ['type' => 'order', 'id' => true]);
        self::assertSame(0, $em->getRepository(TicketSubjectLink::class)->count([]));
    }

    public function testListsAndBodiesThatAreNotAnObjectAreRefused(): void
    {
        $fields = [
            '/support/admin/tickets/ESC-1/links' => ['target_reference', 'link_type'],
            '/support/admin/tickets/ESC-1/side-conversations' => ['subject', 'channel', 'body'],
            '/support/agent/tickets/ESC-1/split' => ['reply_id', 'subject'],
            '/support/agent/tickets/ESC-1/subjects' => ['type', 'id', 'role'],
        ];
        $valid = ['target_reference' => 'ESC-2', 'link_type' => 'related', 'channel' => 'internal', 'body' => 'Text', 'reply_id' => $this->replyId, 'subject' => 'Text', 'type' => 'order', 'id' => '5'];
        foreach ($fields as $url => $names) {
            foreach ($names as $name) {
                $this->client->jsonRequest('POST', $url, [$name => ['a', 'list']] + $valid);
                self::assertResponseStatusCodeSame(400, $url.' '.$name);
            }
            $this->client->request('POST', $url, [], [], ['CONTENT_TYPE' => 'application/json'], 'true');
            self::assertResponseStatusCodeSame(400, $url);
        }
    }
}
