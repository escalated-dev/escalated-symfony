<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Notifications;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Department;
use Escalated\Symfony\Entity\DepartmentAgent;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Entity\TicketFollower;
use Escalated\Symfony\EventListener\TicketMailSubscriber;
use Escalated\Symfony\Mail\MessageIdUtil;
use Escalated\Symfony\Service\AssignmentService;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Service\TicketService;
use Escalated\Symfony\Tests\Kernel\EscalatedKernelTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Mime\Email;

/**
 * Ticket notification email through the booted bundle: the services raise
 * the events, the subscriber picks the recipients and sends one message to
 * each on terminate. The mailer is the null transport; the messages are read
 * from the mailer's message logger.
 */
final class TicketNotificationMailTest extends EscalatedKernelTestCase
{
    private const SECRET = 'fixture-signing-secret';
    private const DOMAIN = 'reply.example.test';

    private TestUser $customer;
    private TestUser $agent;
    private TestUser $otherAgent;
    private TestUser $follower;

    /**
     * @param array<string, mixed> $notifications
     * @param array<string, mixed> $escalated     other bundle options
     */
    private function boot(array $notifications = [], array $escalated = []): void
    {
        self::bootKernel(['escalated' => [
            'user_class' => TestUser::class,
            'inbound_secret' => self::SECRET,
            'mail_domain' => self::DOMAIN,
            'notifications' => $notifications,
        ] + $escalated]);
        static::createSchema();

        $this->customer = $this->user('customer@example.test');
        $this->agent = $this->user('agent@example.test', agent: true);
        $this->otherAgent = $this->user('other@example.test', agent: true);
        $this->follower = $this->user('follower@example.test', agent: true);
    }

    private function bothOn(): void
    {
        $this->boot(['agents_by_email' => true, 'requesters_by_email' => true]);
    }

    public function testNothingIsSentWhileBothSwitchesAreOff(): void
    {
        $this->boot();

        $ticket = $this->guestTicket();
        $this->follow($ticket, $this->follower);
        $this->assignments()->assign($ticket, $this->agent->getId(), $this->otherAgent->getId());
        $this->tickets()->addReply($ticket, null, 'More detail', authorClass: null);
        $this->tickets()->addReply($ticket, $this->agent->getId(), 'On it', authorClass: TestUser::class);
        $this->tickets()->addReply($ticket, $this->agent->getId(), 'Internal', true, TestUser::class);
        $this->tickets()->changeStatus($ticket, Ticket::STATUS_RESOLVED, $this->agent->getId());

        self::assertSame([], $this->sent());
    }

    public function testANewTicketGoesToTheRequesterAndItsAssignee(): void
    {
        $this->bothOn();

        $ticket = (new Ticket())
            ->setSubject('Broken')
            ->setDescription('Help')
            ->setReference('ESC-'.random_int(10000, 99999))
            ->setRequesterId((int) $this->customer->getId())
            ->setRequesterClass(TestUser::class)
            ->setAssignedTo((int) $this->agent->getId());
        $em = static::entityManager();
        $em->persist($ticket);
        $em->flush();

        $sent = $this->sent();
        self::assertSame(['agent@example.test', 'customer@example.test'], self::addresses($sent));
        foreach ($sent as $email) {
            self::assertCount(1, $email->getTo());
            self::assertSame('['.$ticket->getReference().'] New Ticket: Broken', $email->getSubject());
            self::assertSame('<ticket-'.$ticket->getId().'@'.self::DOMAIN.'>', $email->getHeaders()->get('Message-ID')?->getBodyAsString());
            self::assertSame(MessageIdUtil::buildReplyTo((int) $ticket->getId(), self::SECRET, self::DOMAIN), $email->getReplyTo()[0]->getAddress());
        }
        self::assertStringContainsString('/support/agent/tickets/'.$ticket->getReference(), (string) self::to($sent, 'agent@example.test')->getTextBody());
        self::assertStringContainsString('/support/customer/tickets/'.$ticket->getReference(), (string) self::to($sent, 'customer@example.test')->getTextBody());
    }

    public function testChatOpeningAndRepliesStayInChatUntilItEnds(): void
    {
        $this->bothOn();
        $ticket = (new Ticket())
            ->setSubject('Chat')
            ->setDescription('Hello')
            ->setReference('ESC-'.random_int(10000, 99999))
            ->setChannel(Ticket::CHANNEL_CHAT)
            ->setStatus(Ticket::STATUS_LIVE)
            ->setRequesterId((int) $this->customer->getId())
            ->setRequesterClass(TestUser::class)
            ->setAssignedTo((int) $this->agent->getId());
        $em = static::entityManager();
        $em->persist($ticket);
        $em->flush();
        self::assertSame([], $this->sent());

        $this->tickets()->addReply($ticket, $this->agent->getId(), 'In chat', authorClass: TestUser::class);
        $ticket->setChatEndedAt(new \DateTimeImmutable())->setStatus(Ticket::STATUS_OPEN);
        self::assertSame([], $this->sent());

        $this->tickets()->addReply($ticket, $this->agent->getId(), 'Following up', authorClass: TestUser::class);
        self::assertSame(['customer@example.test'], self::addresses($this->sent()));
    }

    public function testAGuestTicketConfirmationGoesToTheGuestEmail(): void
    {
        $this->bothOn();

        $ticket = $this->guestTicket();

        $sent = $this->sent();
        self::assertSame(['guest@example.test'], self::addresses($sent));
        self::assertStringContainsString('We have received your request', (string) $sent[0]->getTextBody());
        self::assertStringContainsString('/support/guest/create', (string) $sent[0]->getTextBody());
        self::assertSame('ESC-'.str_pad((string) $ticket->getId(), 5, '0', \STR_PAD_LEFT), $ticket->getReference());
        self::assertStringContainsString($ticket->getReference(), $sent[0]->getSubject());
    }

    public function testAnAgentReplyGoesToTheRequesterTheFollowersAndNotItsAuthor(): void
    {
        $this->bothOn();
        $ticket = $this->guestTicket();
        $this->assignments()->assign($ticket, $this->agent->getId(), $this->agent->getId());
        $this->follow($ticket, $this->follower);
        $this->follow($ticket, $this->otherAgent);
        $this->sent();

        $reply = $this->tickets()->addReply($ticket, $this->otherAgent->getId(), 'Try turning it off', authorClass: TestUser::class);

        $sent = $this->sent();
        self::assertSame(['agent@example.test', 'follower@example.test', 'guest@example.test'], self::addresses($sent));
        foreach ($sent as $email) {
            self::assertCount(1, $email->getTo());
            self::assertSame('Re: ['.$ticket->getReference().'] Printer on fire', $email->getSubject());
            self::assertSame('<ticket-'.$ticket->getId().'-reply-'.$reply->getId().'@'.self::DOMAIN.'>', $email->getHeaders()->get('Message-ID')?->getBodyAsString());
            self::assertSame('<ticket-'.$ticket->getId().'@'.self::DOMAIN.'>', $email->getHeaders()->get('In-Reply-To')?->getBodyAsString());
            self::assertNull($email->getHeaders()->get('Auto-Submitted'));
            self::assertNotEmpty($email->getReplyTo());
            self::assertStringContainsString('Try turning it off', (string) $email->getTextBody());
        }
        self::assertStringContainsString('other@example.test replied to the ticket.', (string) self::to($sent, 'agent@example.test')->getTextBody());
    }

    public function testACustomerReplyGoesToStaffOnlyWithTheCustomersText(): void
    {
        $this->bothOn();
        $ticket = $this->guestTicket();
        $this->assignments()->assign($ticket, $this->agent->getId(), $this->agent->getId());
        $this->follow($ticket, $this->follower);
        $this->sent();

        $this->tickets()->addReply($ticket, null, 'Still broken, here is a photo');

        $sent = $this->sent();
        self::assertSame(['agent@example.test', 'follower@example.test'], self::addresses($sent));
        self::assertStringContainsString('The customer replied to the ticket.', (string) $sent[0]->getTextBody());
        self::assertStringContainsString('Still broken, here is a photo', (string) $sent[0]->getTextBody());
    }

    /**
     * As escalated-laravel: a note raises note.created for webhooks, plugins
     * and workflows, and its reply mail listens to public replies only.
     */
    public function testAnInternalNoteEmailsNobody(): void
    {
        $this->bothOn();
        $ticket = $this->userTicket();
        $this->assignments()->assign($ticket, $this->agent->getId(), $this->agent->getId());
        $this->follow($ticket, $this->follower);
        $this->follow($ticket, $this->customer);
        $this->sent();

        $this->tickets()->addReply($ticket, $this->otherAgent->getId(), 'Refund approved', true, TestUser::class);

        self::assertSame([], $this->sent());
    }

    public function testAssignmentGoesToTheNewAssigneeUnlessTheyTookItThemselves(): void
    {
        $this->boot(['agents_by_email' => true]);
        $ticket = $this->guestTicket();
        self::assertSame([], $this->sent());

        $this->assignments()->assign($ticket, $this->agent->getId(), $this->agent->getId());
        self::assertSame([], $this->sent());

        $this->assignments()->assign($ticket, $this->otherAgent->getId(), $this->agent->getId());
        $sent = $this->sent();
        self::assertSame(['other@example.test'], self::addresses($sent));
        self::assertSame('['.$ticket->getReference().'] Ticket Assigned to You', $sent[0]->getSubject());
        self::assertSame('auto-generated', $sent[0]->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        self::assertNotEmpty($sent[0]->getReplyTo());
    }

    public function testAStatusChangeGoesToTheRequesterAndFollowersButNotWhoChangedIt(): void
    {
        $this->bothOn();
        $ticket = $this->userTicket();
        $this->follow($ticket, $this->follower);
        $this->follow($ticket, $this->agent);
        $this->sent();

        $this->tickets()->changeStatus($ticket, Ticket::STATUS_RESOLVED, $this->agent->getId());

        $sent = $this->sent();
        self::assertSame(['customer@example.test', 'follower@example.test'], self::addresses($sent));
        self::assertSame('['.$ticket->getReference().'] Status Updated: Resolved', $sent[0]->getSubject());
        self::assertStringContainsString("From: Open\nTo: Resolved", (string) $sent[0]->getTextBody());

        // The requester reopening their own ticket is not mailed about it.
        $this->tickets()->reopen($ticket, $this->customer->getId());
        self::assertSame(['agent@example.test', 'follower@example.test'], self::addresses($this->sent()));
    }

    public function testEachSwitchGatesItsOwnRecipients(): void
    {
        $this->boot(['requesters_by_email' => true]);
        $ticket = $this->guestTicket();
        $this->assignments()->assign($ticket, $this->agent->getId(), $this->otherAgent->getId());
        $this->follow($ticket, $this->follower);
        $this->sent();

        $this->tickets()->addReply($ticket, $this->otherAgent->getId(), 'On it', authorClass: TestUser::class);
        self::assertSame(['guest@example.test'], self::addresses($this->sent()));
    }

    public function testTheAdminSettingWinsOverTheConfiguration(): void
    {
        $this->bothOn();
        $settings = static::getContainer()->get(SettingsService::class);
        $settings->set('notify_agents_by_email', '0');
        $settings->set('notify_requesters_by_email', '0');

        $ticket = $this->guestTicket();
        $this->assignments()->assign($ticket, $this->agent->getId(), $this->otherAgent->getId());

        self::assertSame([], $this->sent());
    }

    public function testMailIsSentOnTerminate(): void
    {
        $this->bothOn();
        $this->guestTicket();
        self::assertSame([], array_filter(self::getMailerMessages(), static fn (object $m): bool => $m instanceof Email));

        static::getContainer()->get('event_dispatcher')->dispatch(
            new TerminateEvent(self::$kernel, new Request(), new Response()),
            KernelEvents::TERMINATE,
        );

        self::assertSame(['guest@example.test'], self::addresses($this->sent()));
    }

    /**
     * With department visibility, staff mail goes only to people who can see
     * the ticket, as mentions and broadcasts do: a follower who has left the
     * ticket's department is not mailed its replies or status changes.
     */
    public function testStaffWhoCannotSeeTheTicketAreNotMailed(): void
    {
        $this->boot(['agents_by_email' => true, 'requesters_by_email' => true], ['visibility' => 'department']);
        $department = (new Department())->setName('Hardware')->setSlug('hardware');
        $em = static::entityManager();
        $em->persist($department);
        $em->persist(new DepartmentAgent($department, (int) $this->agent->getId()));
        $ticket = $this->guestTicket();
        $ticket->setDepartment($department);
        $em->flush();
        $this->assignments()->assign($ticket, $this->agent->getId(), $this->agent->getId());
        $this->follow($ticket, $this->follower);
        $this->sent();

        $this->tickets()->addReply($ticket, null, 'Still broken');
        self::assertSame(['agent@example.test'], self::addresses($this->sent()));

        $this->tickets()->changeStatus($ticket, Ticket::STATUS_RESOLVED, $this->agent->getId());
        self::assertSame(['guest@example.test'], self::addresses($this->sent()));

        // Back in the department, the follower is mailed again.
        $em->persist(new DepartmentAgent($department, (int) $this->follower->getId()));
        $em->flush();
        $this->tickets()->addReply($ticket, null, 'Any news?');
        self::assertSame(['agent@example.test', 'follower@example.test'], self::addresses($this->sent()));
    }

    public function testAUserWithoutAValidAddressIsSkipped(): void
    {
        $this->boot(['agents_by_email' => true]);
        $nameless = $this->user('not-an-address', agent: true);
        $ticket = $this->guestTicket();
        $this->sent();

        $this->assignments()->assign($ticket, $nameless->getId(), $this->agent->getId());

        self::assertSame([], $this->sent());
    }

    private function tickets(): TicketService
    {
        return static::getContainer()->get(TicketService::class);
    }

    private function assignments(): AssignmentService
    {
        return static::getContainer()->get(AssignmentService::class);
    }

    private function guestTicket(): Ticket
    {
        return $this->tickets()->create([
            'subject' => 'Printer on fire',
            'description' => 'It is smoking',
            'guest_name' => 'Gus',
            'guest_email' => 'guest@example.test',
        ]);
    }

    private function userTicket(): Ticket
    {
        return $this->tickets()->create([
            'subject' => 'Account question',
            'description' => 'Where is my invoice?',
            'requester_id' => (int) $this->customer->getId(),
            'requester_class' => TestUser::class,
        ]);
    }

    private function user(string $email, bool $agent = false): TestUser
    {
        $user = new TestUser($email);
        $em = static::getContainer()->get('doctrine')->getManagerForClass(TestUser::class);
        $em->persist($user);
        $em->flush();
        if ($agent) {
            $profile = (new AgentProfile())->setUserId((int) $user->getId());
            static::entityManager()->persist($profile);
            static::entityManager()->flush();
        }

        return $user;
    }

    private function follow(Ticket $ticket, TestUser $user): void
    {
        $follower = (new TicketFollower())->setTicketId((int) $ticket->getId())->setUserId((int) $user->getId());
        static::entityManager()->persist($follower);
        static::entityManager()->flush();
    }

    /**
     * Sends what the subscriber collected (terminate does this in an app)
     * and returns the messages sent since the last call.
     *
     * @return list<Email>
     */
    private function sent(): array
    {
        static::getContainer()->get(TicketMailSubscriber::class)->flush();
        $messages = array_values(array_filter(self::getMailerMessages(), static fn (object $m): bool => $m instanceof Email));
        $new = \array_slice($messages, $this->seen);
        $this->seen = \count($messages);

        return $new;
    }

    private int $seen = 0;

    /**
     * @param list<Email> $sent
     *
     * @return list<string>
     */
    private static function addresses(array $sent): array
    {
        $addresses = array_map(static fn (Email $email): string => $email->getTo()[0]->getAddress(), $sent);
        sort($addresses);

        return $addresses;
    }

    /**
     * @param list<Email> $sent
     */
    private static function to(array $sent, string $address): Email
    {
        foreach ($sent as $email) {
            if ($email->getTo()[0]->getAddress() === $address) {
                return $email;
            }
        }
        self::fail('Nothing was sent to '.$address);
    }
}
