<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Notifications;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\EventListener\TicketMailSubscriber;
use Escalated\Symfony\Mail\InboundEmailSettings;
use Escalated\Symfony\Mail\MessageIdUtil;
use Escalated\Symfony\Mail\TicketMailRecipient;
use Escalated\Symfony\Mail\TicketMailSettings;
use Escalated\Symfony\Mail\TicketNotificationMailer;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Service\TicketService;
use Escalated\Symfony\Tests\Kernel\EscalatedKernelTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Symfony\Component\Mime\Email;

/**
 * Which Reply-To each recipient's copy of a ticket notification carries, and
 * what agent replies by email add to the body, as escalated-laravel's
 * AgentReplyAddressNotificationTest.
 */
final class AgentReplyAddressNotificationTest extends EscalatedKernelTestCase
{
    private const SECRET = 'fixture-signing-secret';
    private const DOMAIN = 'reply.example.test';

    private TestUser $customer;
    private TestUser $agent;
    private Ticket $ticket;
    private Reply $reply;

    private function boot(string $secret = self::SECRET): void
    {
        self::bootKernel(['escalated' => [
            'user_class' => TestUser::class,
            'inbound_secret' => $secret,
            'mail_domain' => self::DOMAIN,
        ]]);
        static::createSchema();

        $this->customer = $this->user('customer@example.test');
        $this->agent = $this->user('agent@example.test', agent: true);
        $this->ticket = $this->tickets()->create([
            'subject' => 'Printer on fire',
            'description' => 'The printer is on fire.',
            'requester_id' => (int) $this->customer->getId(),
            'requester_class' => TestUser::class,
        ]);
        $this->reply = $this->tickets()->addReply($this->ticket, $this->customer->getId(), 'It is still smoking.', authorClass: TestUser::class);
    }

    public function testEveryRecipientGetsTodaysReplyToWhileAgentRepliesAreOff(): void
    {
        $this->boot();
        $expected = MessageIdUtil::buildReplyTo((int) $this->ticket->getId(), self::SECRET, self::DOMAIN);

        foreach (TicketNotificationMailer::KINDS as $kind) {
            foreach ([$this->staff($this->agent), $this->requester()] as $recipient) {
                $email = $this->build($kind, $recipient);
                self::assertSame($expected, $email->getReplyTo()[0]->getAddress(), $kind);
                self::assertStringNotContainsString('##-', (string) $email->getTextBody(), $kind);
                self::assertStringNotContainsString('#note', (string) $email->getTextBody(), $kind);
                self::assertStringNotContainsString('##-', (string) $email->getHtmlBody(), $kind);
            }
        }
    }

    public function testTheBodiesAreUnchangedWhileTheOptionsAreOff(): void
    {
        $this->boot();
        $before = [];
        foreach (TicketNotificationMailer::KINDS as $kind) {
            $before[$kind] = [(string) $this->build($kind, $this->staff($this->agent))->getTextBody(), (string) $this->build($kind, $this->staff($this->agent))->getHtmlBody()];
        }

        // The settings exist but are off: nothing changes.
        $this->setting(InboundEmailSettings::AGENT_REPLIES_ENABLED, '0');
        $this->setting(InboundEmailSettings::STRIP_QUOTED_REQUESTER_REPLIES, '0');
        foreach (TicketNotificationMailer::KINDS as $kind) {
            $email = $this->build($kind, $this->staff($this->agent));
            self::assertSame($before[$kind], [(string) $email->getTextBody(), (string) $email->getHtmlBody()], $kind);
            self::assertStringStartsWith('Hi ', (string) $email->getTextBody(), $kind);
        }
    }

    public function testAStaffRecipientGetsTheirOwnReplyToWhileAgentRepliesAreOn(): void
    {
        $this->boot();
        $this->setting(InboundEmailSettings::AGENT_REPLIES_ENABLED, '1');
        $agentAddress = MessageIdUtil::buildAgentReplyTo((int) $this->ticket->getId(), (int) $this->agent->getId(), self::SECRET, self::DOMAIN);
        $requesterAddress = MessageIdUtil::buildReplyTo((int) $this->ticket->getId(), self::SECRET, self::DOMAIN);

        foreach (TicketNotificationMailer::KINDS as $kind) {
            self::assertSame($agentAddress, $this->build($kind, $this->staff($this->agent))->getReplyTo()[0]->getAddress(), $kind);
            self::assertSame($requesterAddress, $this->build($kind, $this->requester())->getReplyTo()[0]->getAddress(), $kind);
        }
    }

    public function testAStaffMemberWhoIsTheRequesterKeepsTheTicketsReplyTo(): void
    {
        $this->boot();
        $this->setting(InboundEmailSettings::AGENT_REPLIES_ENABLED, '1');
        $ticket = $this->tickets()->create([
            'subject' => 'My own laptop',
            'requester_id' => (int) $this->agent->getId(),
            'requester_class' => TestUser::class,
        ]);

        $email = static::getContainer()->get(TicketNotificationMailer::class)->build(TicketNotificationMailer::NEW_TICKET, $ticket, $this->staff($this->agent));

        self::assertSame(MessageIdUtil::buildReplyTo((int) $ticket->getId(), self::SECRET, self::DOMAIN), $email->getReplyTo()[0]->getAddress());
    }

    public function testARecipientWhoIsNotStaffKeepsTheTicketsReplyTo(): void
    {
        $this->boot();
        $this->setting(InboundEmailSettings::AGENT_REPLIES_ENABLED, '1');
        $follower = $this->user('follower@example.test');

        $email = $this->build(TicketNotificationMailer::REPLY, $this->staff($follower));

        self::assertSame(MessageIdUtil::buildReplyTo((int) $this->ticket->getId(), self::SECRET, self::DOMAIN), $email->getReplyTo()[0]->getAddress());
        self::assertStringNotContainsString('#note', (string) $email->getTextBody());
    }

    public function testNoReplyToWithoutAnInboundSecretEvenWithAgentRepliesOn(): void
    {
        $this->boot('');
        $this->setting(InboundEmailSettings::AGENT_REPLIES_ENABLED, '1');

        $email = $this->build(TicketNotificationMailer::NEW_TICKET, $this->staff($this->agent));

        self::assertSame([], $email->getReplyTo());
        self::assertStringNotContainsString('##-', (string) $email->getTextBody());
    }

    public function testAgentNotificationsShowTheCustomersWordsTheMarkerAndTheHint(): void
    {
        $this->boot();
        $this->setting(InboundEmailSettings::AGENT_REPLIES_ENABLED, '1');

        $reply = $this->build(TicketNotificationMailer::REPLY, $this->staff($this->agent), fromCustomer: true);
        $new = $this->build(TicketNotificationMailer::NEW_TICKET, $this->staff($this->agent));
        $customerCopy = $this->build(TicketNotificationMailer::REPLY, $this->requester());

        foreach ([$reply, $new] as $email) {
            foreach ([(string) $email->getTextBody(), (string) $email->getHtmlBody()] as $body) {
                self::assertStringContainsString('##- Reply above this line -##', $body);
                self::assertStringContainsString('Reply to this email to answer the customer, or start with #note for an internal note.', $body);
            }
        }
        self::assertStringStartsWith("##- Reply above this line -##\n", (string) $reply->getTextBody());
        self::assertStringContainsString('It is still smoking.', (string) $reply->getTextBody());
        self::assertStringContainsString('The printer is on fire.', (string) $new->getTextBody());
        self::assertStringContainsString('##- Reply above this line -##', (string) $customerCopy->getTextBody());
        self::assertStringNotContainsString('#note', (string) $customerCopy->getTextBody());
    }

    public function testRequestersGetTheMarkerWhenOnlyRequesterStrippingIsOn(): void
    {
        $this->boot();
        $this->setting(InboundEmailSettings::STRIP_QUOTED_REQUESTER_REPLIES, '1');

        $email = $this->build(TicketNotificationMailer::REPLY, $this->requester());

        self::assertStringContainsString('##- Reply above this line -##', (string) $email->getTextBody());
        self::assertSame(MessageIdUtil::buildReplyTo((int) $this->ticket->getId(), self::SECRET, self::DOMAIN), $email->getReplyTo()[0]->getAddress());
    }

    public function testTheAssigneesNotificationCarriesTheirAddressThroughTheMailSubscriber(): void
    {
        $this->boot();
        $settings = static::getContainer()->get(SettingsService::class);
        $settings->set(TicketMailSettings::AGENTS, '1');
        $settings->set(InboundEmailSettings::AGENT_REPLIES_ENABLED, '1');
        $this->ticket->setAssignedTo((int) $this->agent->getId());
        static::entityManager()->flush();
        $subscriber = static::getContainer()->get(TicketMailSubscriber::class);
        $subscriber->flush();
        $before = \count(self::getMailerMessages());

        $this->tickets()->addReply($this->ticket, $this->customer->getId(), 'Any news?', authorClass: TestUser::class);
        $subscriber->flush();

        $sent = \array_slice(array_values(array_filter(self::getMailerMessages(), static fn (object $m): bool => $m instanceof Email)), $before);
        self::assertCount(1, $sent);
        self::assertSame('agent@example.test', $sent[0]->getTo()[0]->getAddress());
        self::assertSame(
            MessageIdUtil::buildAgentReplyTo((int) $this->ticket->getId(), (int) $this->agent->getId(), self::SECRET, self::DOMAIN),
            $sent[0]->getReplyTo()[0]->getAddress(),
        );
    }

    private function build(string $kind, TicketMailRecipient $recipient, bool $fromCustomer = false): Email
    {
        return static::getContainer()->get(TicketNotificationMailer::class)->build(
            $kind,
            $this->ticket,
            $recipient,
            null,
            TicketNotificationMailer::REPLY === $kind ? $this->reply : null,
            null,
            $fromCustomer,
            TicketNotificationMailer::STATUS_CHANGED === $kind ? ['from' => 'Open', 'to' => 'In Progress'] : [],
        );
    }

    private function staff(TestUser $user): TicketMailRecipient
    {
        return new TicketMailRecipient($user->getEmail(), 'Dana', $user->getId(), true);
    }

    private function requester(): TicketMailRecipient
    {
        return new TicketMailRecipient($this->customer->getEmail(), 'Sam', $this->customer->getId(), false);
    }

    private function setting(string $key, string $value): void
    {
        static::getContainer()->get(SettingsService::class)->set($key, $value);
    }

    private function tickets(): TicketService
    {
        return static::getContainer()->get(TicketService::class);
    }

    private function user(string $email, bool $agent = false): TestUser
    {
        $user = new TestUser($email);
        $em = static::getContainer()->get('doctrine')->getManagerForClass(TestUser::class);
        $em->persist($user);
        $em->flush();
        if ($agent) {
            static::entityManager()->persist((new AgentProfile())->setUserId((int) $user->getId()));
            static::entityManager()->flush();
        }

        return $user;
    }
}
