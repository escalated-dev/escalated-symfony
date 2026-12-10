<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\InboundEmail;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Mail\MessageIdUtil;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Escalated\Symfony\Tests\Mail\QuotedReplyTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * `inbound_email.reopen_on_reply`: what an emailed reply does to a resolved or
 * closed ticket, set separately for requester and agent replies, and
 * `strip_quoted_requester_replies`, as escalated-laravel's
 * ReopenOnEmailReplyTest and RequesterQuotedReplyTest.
 */
final class ReopenOnEmailReplyTest extends EscalatedWebTestCase
{
    private const WEBHOOK = '/support/escalated/webhook/email/inbound';
    private const SECRET = 'inbound-test-secret';
    private const DOMAIN = 'support.example.com';

    private KernelBrowser $client;
    private TestUser $customer;
    private TestUser $agent;

    /**
     * @param array<string, mixed> $inboundEmail `inbound_email` options over the test's own
     */
    private function boot(array $inboundEmail = []): void
    {
        $this->client = static::clientWithSchema(['escalated' => [
            'user_class' => TestUser::class,
            'inbound_secret' => self::SECRET,
            'mail_domain' => self::DOMAIN,
            'inbound_email' => ['agent_replies' => ['enabled' => true, 'trusted_authserv_ids' => ['mx.test']]] + $inboundEmail,
        ]]);

        $em = static::getContainer()->get('doctrine')->getManagerForClass(TestUser::class);
        $this->customer = new TestUser('sam@customer.test');
        $this->agent = new TestUser('dana@example.com');
        $em->persist($this->customer);
        $em->persist($this->agent);
        $em->flush();
        static::entityManager()->persist((new AgentProfile())->setUserId((int) $this->agent->getId()));
        static::entityManager()->flush();
    }

    #[DataProvider('modes')]
    public function testEachKindOfReplyFollowsItsSetting(string $kind, string $mode, string $from, string $expected): void
    {
        $this->boot();
        $this->setting('reopen_on_'.$kind.'_reply', $mode);
        $ticket = $this->ticketIn($from);

        $this->emailedReply($kind, $ticket);

        self::assertSame($expected, $this->statusOf($ticket));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function modes(): iterable
    {
        foreach (['requester', 'agent'] as $kind) {
            yield "{$kind}, always, resolved" => [$kind, 'always', Ticket::STATUS_RESOLVED, Ticket::STATUS_REOPENED];
            yield "{$kind}, always, closed" => [$kind, 'always', Ticket::STATUS_CLOSED, Ticket::STATUS_REOPENED];
            yield "{$kind}, resolved_only, resolved" => [$kind, 'resolved_only', Ticket::STATUS_RESOLVED, Ticket::STATUS_REOPENED];
            yield "{$kind}, resolved_only, closed" => [$kind, 'resolved_only', Ticket::STATUS_CLOSED, Ticket::STATUS_CLOSED];
            yield "{$kind}, never, resolved" => [$kind, 'never', Ticket::STATUS_RESOLVED, Ticket::STATUS_RESOLVED];
            yield "{$kind}, never, closed" => [$kind, 'never', Ticket::STATUS_CLOSED, Ticket::STATUS_CLOSED];
        }
    }

    public function testByDefaultRequesterRepliesReopenAndAgentRepliesLeaveTheStatusAlone(): void
    {
        $this->boot();
        $requesterTicket = $this->ticketIn(Ticket::STATUS_CLOSED);
        $agentTicket = $this->ticketIn(Ticket::STATUS_RESOLVED);

        $this->emailedReply('requester', $requesterTicket);
        $this->emailedReply('agent', $agentTicket);

        self::assertSame(Ticket::STATUS_REOPENED, $this->statusOf($requesterTicket));
        self::assertSame(Ticket::STATUS_RESOLVED, $this->statusOf($agentTicket));
    }

    public function testTheConfigurationSetsTheModeUntilAnAdminSavesOne(): void
    {
        $this->boot(['reopen_on_reply' => ['requester' => 'never', 'agent' => 'always']]);
        $requesterTicket = $this->ticketIn(Ticket::STATUS_RESOLVED);
        $agentTicket = $this->ticketIn(Ticket::STATUS_RESOLVED);

        $this->emailedReply('requester', $requesterTicket);
        $this->emailedReply('agent', $agentTicket);

        self::assertSame(Ticket::STATUS_RESOLVED, $this->statusOf($requesterTicket));
        self::assertSame(Ticket::STATUS_REOPENED, $this->statusOf($agentTicket));

        // The admin setting overrides the configuration.
        $this->setting('reopen_on_requester_reply', 'always');
        $this->setting('reopen_on_agent_reply', 'never');
        $requesterTicket = $this->ticketIn(Ticket::STATUS_RESOLVED);
        $agentTicket = $this->ticketIn(Ticket::STATUS_RESOLVED);

        $this->emailedReply('requester', $requesterTicket);
        $this->emailedReply('agent', $agentTicket);

        self::assertSame(Ticket::STATUS_REOPENED, $this->statusOf($requesterTicket));
        self::assertSame(Ticket::STATUS_RESOLVED, $this->statusOf($agentTicket));
    }

    public function testAnInternalNoteByEmailNeverReopens(): void
    {
        $this->boot();
        $this->setting('reopen_on_agent_reply', 'always');
        $ticket = $this->ticketIn(Ticket::STATUS_RESOLVED);

        $this->emailedReply('agent', $ticket, "#note\nChecked the logs.");

        self::assertSame(Ticket::STATUS_RESOLVED, $this->statusOf($ticket));
        self::assertTrue($this->replies($ticket)[0]->isInternalNote());
    }

    public function testARequesterReplyIsKeptWholeByDefaultAsBefore(): void
    {
        $this->boot();
        $ticket = $this->ticketIn(Ticket::STATUS_OPEN);
        $body = QuotedReplyTest::fixture('apple-ios.txt');

        $this->emailedReply('requester', $ticket, $body);

        self::assertSame($body, $this->replies($ticket)[0]->getBody());
    }

    public function testQuotedHistoryIsCutFromARequesterReplyWhenTurnedOnInTheConfiguration(): void
    {
        $this->boot(['strip_quoted_requester_replies' => true]);
        $ticket = $this->ticketIn(Ticket::STATUS_OPEN);

        $this->emailedReply('requester', $ticket, QuotedReplyTest::fixture('apple-ios.txt'));

        self::assertSame("Thanks, that fixed it.\n\nSent from my iPhone", $this->replies($ticket)[0]->getBody());
    }

    public function testQuotedHistoryIsCutFromARequesterReplyWhenTurnedOnInSettings(): void
    {
        $this->boot();
        $this->setting('strip_quoted_requester_replies', '1');
        $ticket = $this->ticketIn(Ticket::STATUS_OPEN);

        $this->emailedReply('requester', $ticket, QuotedReplyTest::fixture('apple-ios.txt'));

        self::assertSame("Thanks, that fixed it.\n\nSent from my iPhone", $this->replies($ticket)[0]->getBody());
    }

    public function testANewTicketFromAForwardedMessageKeepsItsQuotedHistory(): void
    {
        $this->boot(['strip_quoted_requester_replies' => true]);
        $body = "Please look at this.\n\n-----Original Message-----\nFrom: Vendor\nSent: Monday\n\nThe order is late.";

        $response = $this->post('sam@customer.test', 'support@'.self::DOMAIN, $body);

        self::assertSame('created', $response['status']);
        $ticket = static::entityManager()->getRepository(Ticket::class)->find($response['ticket_id']);
        self::assertSame($body, $ticket?->getDescription());
    }

    private function ticketIn(string $status): Ticket
    {
        $ticket = (new Ticket())
            ->setSubject('Printer on fire')
            ->setStatus($status)
            ->setReference('ESC-'.random_int(10000, 99999))
            ->setRequesterId((int) $this->customer->getId())
            ->setRequesterClass(TestUser::class);
        static::entityManager()->persist($ticket);
        static::entityManager()->flush();

        return $ticket;
    }

    private function emailedReply(string $kind, Ticket $ticket, string $body = 'One more thing.'): void
    {
        $agent = 'agent' === $kind;
        $to = $agent
            ? (string) MessageIdUtil::buildAgentReplyTo((int) $ticket->getId(), (int) $this->agent->getId(), self::SECRET, self::DOMAIN)
            : MessageIdUtil::buildReplyTo((int) $ticket->getId(), self::SECRET, self::DOMAIN);

        $response = $this->post($agent ? 'dana@example.com' : 'sam@customer.test', $to, $body);

        self::assertSame('matched', $response['status']);
        self::assertCount(1, $this->replies($ticket));
    }

    private function statusOf(Ticket $ticket): ?string
    {
        static::entityManager()->clear();

        return static::entityManager()->getRepository(Ticket::class)->find($ticket->getId())?->getStatus();
    }

    /**
     * @return list<Reply>
     */
    private function replies(Ticket $ticket): array
    {
        return array_values(static::entityManager()->getRepository(Reply::class)->findBy(['ticket' => $ticket->getId()]));
    }

    private function setting(string $key, string $value): void
    {
        static::getContainer()->get(SettingsService::class)->set($key, $value);
    }

    /**
     * @return array<string, mixed>
     */
    private function post(string $from, string $to, string $text): array
    {
        $domain = substr($from, (int) strrpos($from, '@') + 1);
        $this->client->request('POST', self::WEBHOOK.'?adapter=mailgun', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ESCALATED_INBOUND_SECRET' => self::SECRET,
        ], (string) json_encode([
            'sender' => $from,
            'from' => $from,
            'recipient' => $to,
            'subject' => 'RE: hello',
            'body-plain' => $text,
            'Message-Id' => '<'.bin2hex(random_bytes(8)).'@mail.test>',
            'message-headers' => (string) json_encode([['Authentication-Results', 'mx.test; dmarc=pass header.from='.$domain]]),
        ]));

        self::assertResponseStatusCodeSame(202);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }
}
