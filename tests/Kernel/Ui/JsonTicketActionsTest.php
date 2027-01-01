<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Ui;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\SideConversation;
use Escalated\Symfony\Entity\SideConversationReply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketLink;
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
        $this->client = static::clientWithSchema(['escalated' => ['user_class' => TestUser::class]]);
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
}
