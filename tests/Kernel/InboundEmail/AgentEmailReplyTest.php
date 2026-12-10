<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\InboundEmail;

use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Department;
use Escalated\Symfony\Entity\DepartmentAgent;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\EventListener\TicketMailSubscriber;
use Escalated\Symfony\Mail\InboundEmailSettings;
use Escalated\Symfony\Mail\MessageIdUtil;
use Escalated\Symfony\Mail\TicketMailSettings;
use Escalated\Symfony\Service\SettingsService;
use Escalated\Symfony\Tests\Kernel\EscalatedWebTestCase;
use Escalated\Symfony\Tests\Kernel\Fixtures\Entity\TestUser;
use Escalated\Symfony\Tests\Mail\QuotedReplyTest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Mime\Email;

/**
 * Agent reply by email, through the inbound webhook, as escalated-laravel's
 * AgentEmailReplyTest: a staff member answers a notification from their own
 * mailbox and the reply posts on the ticket as them, or is rejected with a
 * reason and never opens a ticket.
 */
final class AgentEmailReplyTest extends EscalatedWebTestCase
{
    private const WEBHOOK = '/support/escalated/webhook/email/inbound';
    private const SECRET = 'inbound-test-secret';
    private const DOMAIN = 'support.example.com';
    /** What dmarc=pass looks like from our own receiving server, which the test trusts. */
    private const DMARC_PASS = 'mx.support.example.com; dmarc=pass header.from=example.com';

    private KernelBrowser $client;
    private TestUser $customer;
    private TestUser $agent;
    private Ticket $ticket;

    /**
     * @param array<string, mixed> $escalated    other bundle options
     * @param array<string, mixed> $agentReplies `inbound_email.agent_replies` options over the test's own
     */
    private function boot(array $escalated = [], array $agentReplies = []): void
    {
        $this->client = static::clientWithSchema(['escalated' => [
            'user_class' => TestUser::class,
            'inbound_secret' => self::SECRET,
            'mail_domain' => self::DOMAIN,
            'inbound_email' => ['agent_replies' => array_replace(['enabled' => true, 'trusted_authserv_ids' => ['mx.support.example.com']], $agentReplies)],
        ] + $escalated]);

        $this->customer = $this->user('sam@customer.test');
        $this->agent = $this->user('dana@example.com', agent: true);
        $this->ticket = (new Ticket())
            ->setSubject('Printer on fire')
            ->setStatus(Ticket::STATUS_OPEN)
            ->setReference('ESC-00042')
            ->setRequesterId((int) $this->customer->getId())
            ->setRequesterClass(TestUser::class);
        static::entityManager()->persist($this->ticket);
        static::entityManager()->flush();
        // Ticket mail from here on, so the tests see only what follows.
        static::getContainer()->get(TicketMailSubscriber::class)->flush();
        $this->setting(TicketMailSettings::AGENTS, '1');
        $this->setting(TicketMailSettings::REQUESTERS, '1');
    }

    public function testAnAgentReplyPostsOnTheTicketAndMailsTheCustomerOnce(): void
    {
        $this->boot();

        $body = $this->deliver($this->agentAddress());

        self::assertSame('matched', $body['status']);
        self::assertSame($this->ticket->getId(), $body['ticket_id']);
        $replies = $this->replies();
        self::assertCount(1, $replies);
        self::assertSame($body['reply_id'], $replies[0]->getId());
        self::assertSame((string) $this->agent->getId(), (string) $replies[0]->getAuthorId());
        self::assertSame(TestUser::class, $replies[0]->getAuthorClass());
        self::assertFalse($replies[0]->isInternalNote());
        self::assertSame('The replacement ships Monday.', $replies[0]->getBody());
        self::assertSame(1, $this->ticketCount());

        $mail = $this->mail();
        self::assertSame(['sam@customer.test'], self::recipients($mail));
        self::assertStringContainsString('The replacement ships Monday.', (string) $mail[0]->getTextBody());
    }

    public function testTheAgentAddressIsFoundInDeliveredToWhenTheProviderReportsAnotherRecipient(): void
    {
        $this->boot();

        $body = $this->deliver('support@support.example.com', headers: [['Name' => 'Delivered-To', 'Value' => $this->agentAddress()]]);

        self::assertSame('matched', $body['status']);
        self::assertCount(1, $this->replies());
    }

    public function testAnAgentWritingToTheRequesterAddressKeepsTodaysBehaviour(): void
    {
        $this->boot();

        $body = $this->deliver(MessageIdUtil::buildReplyTo((int) $this->ticket->getId(), self::SECRET, self::DOMAIN));

        self::assertSame('created', $body['status']);
        self::assertNotSame($this->ticket->getId(), $body['ticket_id']);
        self::assertSame(2, $this->ticketCount());
        self::assertCount(0, $this->replies());
    }

    public function testAReplyFromAnotherFromAddressIsRejectedAndTheAgentIsToldAtTheirStoredAddress(): void
    {
        $this->boot();

        $body = $this->deliver($this->agentAddress(), from: 'attacker@evil.test');

        $this->assertRejected($body, 'sender_mismatch');
        $mail = $this->mail();
        self::assertSame(['dana@example.com'], self::recipients($mail));
        self::assertSame('Your reply to '.$this->ticket->getReference().' did not post', $mail[0]->getSubject());
        self::assertStringContainsString('does not match your account', (string) $mail[0]->getTextBody());
        self::assertStringContainsString('/support/agent/tickets/'.$this->ticket->getReference(), (string) $mail[0]->getTextBody());
        self::assertSame('auto-generated', $mail[0]->getHeaders()->get('Auto-Submitted')?->getBodyAsString());
        self::assertSame([], $mail[0]->getReplyTo());
    }

    public function testAReplyThatFailsDmarcIsRejectedWhileAuthenticationIsRequired(): void
    {
        $this->boot();

        $body = $this->deliver($this->agentAddress(), authentication: 'mx.support.example.com; spf=fail smtp.mailfrom=example.com; dkim=none; dmarc=fail header.from=example.com');

        $this->assertRejected($body, 'not_authenticated');
        self::assertSame(['dana@example.com'], self::recipients($this->mail()));
    }

    public function testAReplyWithNoAuthenticationResultsIsRejectedWhileAuthenticationIsRequired(): void
    {
        $this->boot();

        $this->assertRejected($this->deliver($this->agentAddress(), authentication: null), 'not_authenticated');
    }

    public function testHeaderResultsAreRejectedWhileNoTrustedAuthservIdIsSetAndTheAgentIsToldSetupIsUnfinished(): void
    {
        $this->boot(agentReplies: ['trusted_authserv_ids' => []]);

        // A passing header, as the sender could have written it themselves.
        $body = $this->deliver($this->agentAddress());

        $this->assertRejected($body, 'authentication_not_configured');
        $mail = $this->mail();
        self::assertCount(1, $mail);
        self::assertStringContainsString('An administrator needs to finish the setup', (string) $mail[0]->getTextBody());
    }

    public function testHeaderResultsFromATrustedAuthservIdSavedOnTheSettingsPageAreAccepted(): void
    {
        $this->boot(agentReplies: ['trusted_authserv_ids' => []]);
        $this->setting(InboundEmailSettings::AGENT_REPLIES_TRUSTED_AUTHSERV_IDS, 'mx.other.test, mx.support.example.com');

        self::assertSame('matched', $this->deliver($this->agentAddress())['status']);
        self::assertCount(1, $this->replies());
    }

    public function testHeaderResultsFromAnUntrustedAuthservIdAreRejected(): void
    {
        $this->boot();

        $body = $this->deliver($this->agentAddress(), authentication: 'mx.attacker.test; dmarc=pass header.from=example.com');

        $this->assertRejected($body, 'not_authenticated');
    }

    public function testSesVerdictsAreAcceptedWithNoTrustedAuthservId(): void
    {
        $this->boot(agentReplies: ['trusted_authserv_ids' => []]);

        $message = (string) json_encode([
            'mail' => [
                'source' => 'dana@example.com',
                'headers' => [['name' => 'Message-ID', 'value' => '<ses-1@example.com>']],
                'commonHeaders' => ['from' => ['Dana <dana@example.com>'], 'to' => [$this->agentAddress()], 'subject' => 'RE: Printer on fire'],
            ],
            'receipt' => ['spfVerdict' => ['status' => 'PASS'], 'dkimVerdict' => ['status' => 'PASS'], 'dmarcVerdict' => ['status' => 'PASS']],
            'content' => base64_encode("Content-Type: text/plain\r\n\r\nShipped today."),
        ]);
        $body = $this->post('ses', ['Type' => 'Notification', 'Message' => $message]);

        self::assertSame('matched', $body['status']);
        self::assertSame('Shipped today.', $this->replies()[0]->getBody());
    }

    public function testAnUnauthenticatedReplyIsAcceptedWhenAuthenticationIsNotRequired(): void
    {
        $this->boot();
        $this->setting(InboundEmailSettings::AGENT_REPLIES_REQUIRE_AUTHENTICATION, '0');

        self::assertSame('matched', $this->deliver($this->agentAddress(), authentication: null)['status']);
    }

    #[DataProvider('forgedAddresses')]
    public function testATamperedOrRepointedAddressIsRejectedWithoutANotice(string $forgery): void
    {
        $this->boot();
        $other = $this->user('other@example.com', agent: true);
        $address = $this->agentAddress();
        $address = match ($forgery) {
            'tampered MAC' => (string) preg_replace('/\.[a-f0-9]{16}@/', '.0123456789abcdef@', $address),
            'another user id' => str_replace('.a'.$this->agent->getId().'.', '.a'.$other->getId().'.', $address),
            default => str_replace('reply+'.$this->ticket->getId().'.', 'reply+'.((int) $this->ticket->getId() + 1).'.', $address),
        };

        $body = $this->deliver($address);

        self::assertSame('rejected', $body['status']);
        self::assertSame('invalid_address', $body['reason']);
        self::assertSame(1, $this->ticketCount());
        self::assertCount(0, $this->replies());
        self::assertSame([], $this->mail());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function forgedAddresses(): iterable
    {
        yield 'tampered MAC' => ['tampered MAC'];
        yield 'another user id' => ['another user id'];
        yield 'another ticket id' => ['another ticket id'];
    }

    public function testAnAddressNamingNoUserIsRejectedWithoutANotice(): void
    {
        $this->boot();

        $body = $this->deliver((string) MessageIdUtil::buildAgentReplyTo((int) $this->ticket->getId(), 999, self::SECRET, self::DOMAIN));

        self::assertSame('unknown_user', $body['reason']);
        self::assertSame([], $this->mail());
    }

    public function testAReplyToATicketThatIsGoneIsRejectedAndTheAgentIsTold(): void
    {
        $this->boot();

        $body = $this->deliver((string) MessageIdUtil::buildAgentReplyTo(9999, (int) $this->agent->getId(), self::SECRET, self::DOMAIN));

        self::assertSame('ticket_not_found', $body['reason']);
        $mail = $this->mail();
        self::assertSame('Your reply to #9999 did not post', $mail[0]->getSubject());
    }

    public function testAReplyFromAnAgentWhoLostAccessToTheTicketsDepartmentIsRejected(): void
    {
        $this->boot(['visibility' => 'department']);
        $department = (new Department())->setName('Hardware')->setSlug('hardware');
        static::entityManager()->persist($department);
        $this->ticket->setDepartment($department);
        static::entityManager()->flush();

        $this->assertRejected($this->deliver($this->agentAddress()), 'no_access');
        $mail = $this->mail();
        self::assertSame(['dana@example.com'], self::recipients($mail));
        self::assertStringNotContainsString('/agent/tickets/', (string) $mail[0]->getTextBody());

        // Back in the department, the same kind of reply posts.
        static::entityManager()->persist(new DepartmentAgent($department, (int) $this->agent->getId()));
        static::entityManager()->flush();
        self::assertSame('matched', $this->deliver($this->agentAddress())['status']);
    }

    public function testAnAdminMayReplyByEmail(): void
    {
        $this->boot();
        $admin = $this->user('boss@example.com', roles: ['ROLE_ESCALATED_ADMIN']);

        $body = $this->deliver((string) MessageIdUtil::buildAgentReplyTo((int) $this->ticket->getId(), (int) $admin->getId(), self::SECRET, self::DOMAIN), from: 'boss@example.com');

        self::assertSame('matched', $body['status']);
    }

    public function testAReplyFromSomeoneWhoIsNoLongerStaffIsRejected(): void
    {
        $this->boot();
        $profile = static::entityManager()->getRepository(AgentProfile::class)->findOneBy(['userId' => $this->agent->getId()]);
        self::assertNotNull($profile);
        static::entityManager()->remove($profile);
        static::entityManager()->flush();

        $this->assertRejected($this->deliver($this->agentAddress()), 'no_access');
    }

    public function testAReplyFromADomainThatIsNotAllowedIsRejected(): void
    {
        $this->boot(agentReplies: ['allowed_domains' => ['corp.example.net']]);

        $this->assertRejected($this->deliver($this->agentAddress()), 'domain_not_allowed');

        $this->setting(InboundEmailSettings::AGENT_REPLIES_ALLOWED_DOMAINS, 'example.com, corp.example.net');
        self::assertSame('matched', $this->deliver($this->agentAddress())['status']);
    }

    #[DataProvider('quotedReplies')]
    public function testOnlyTheNewTextOfAnAgentReplyWithQuotedHistoryIsSaved(string $fixture, string $expected): void
    {
        $this->boot();

        $this->deliver($this->agentAddress(), text: QuotedReplyTest::fixture($fixture));

        self::assertSame($expected, $this->replies()[0]->getBody());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function quotedReplies(): iterable
    {
        yield 'Gmail' => ['gmail.txt', "I've reset the printer queue. Can you try again and let me know?\n\nDana"];
        yield 'Outlook' => ['outlook.txt', "Hi Sam,\n\nThe replacement ships Monday.\n\nRegards,\nDana Agent"];
        yield 'Apple Mail' => ['apple-macos.txt', "Will do, I'll send the label today."];
    }

    public function testOnlyTheNewMarkupOfAnHtmlOnlyAgentReplyIsSaved(): void
    {
        $this->boot();

        $this->deliver($this->agentAddress(), text: '', html: QuotedReplyTest::fixture('outlook.html'));

        $saved = $this->replies()[0]->getBody();
        self::assertStringContainsString('<i>Monday</i>', $saved);
        self::assertStringNotContainsString('From:', $saved);
        self::assertStringNotContainsString('Reply above this line', $saved);
    }

    public function testAnAgentReplyWithNothingAboveTheQuoteIsRejected(): void
    {
        $this->boot();

        $body = $this->deliver($this->agentAddress(), text: "On Tue, Dec 9, 2026 at 10:15 AM Acme <x@y.test> wrote:\n> ##- Reply above this line -##\n> old");

        $this->assertRejected($body, 'empty_body');
    }

    public function testANoteReplyIsSavedAsAnInternalNoteAndDoesNotMailTheCustomer(): void
    {
        $this->boot();

        $this->deliver($this->agentAddress(), text: "\n#note\nCustomer is on the legacy plan, check billing first.\n\nOn Tue, Dec 9, 2026 at 10:15 AM Acme <x@y.test> wrote:\n> old");

        $replies = $this->replies();
        self::assertCount(1, $replies);
        self::assertTrue($replies[0]->isInternalNote());
        self::assertSame('Customer is on the legacy plan, check billing first.', $replies[0]->getBody());
        self::assertSame((string) $this->agent->getId(), (string) $replies[0]->getAuthorId());
        self::assertSame([], $this->mail());
    }

    public function testNoteIsOnlyACommandAsTheExactFirstLine(): void
    {
        $this->boot();

        $this->deliver($this->agentAddress(), text: "See #note below\n#note");

        self::assertFalse($this->replies()[0]->isInternalNote());
    }

    public function testAnHtmlNoteReplyIsSavedAsAnInternalNote(): void
    {
        $this->boot();

        $this->deliver($this->agentAddress(), text: '', html: '<div>#NOTE<br>Checked the <b>logs</b>.</div>');

        $reply = $this->replies()[0];
        self::assertTrue($reply->isInternalNote());
        self::assertSame('<div>Checked the <b>logs</b>.</div>', $reply->getBody());
    }

    public function testAnOutOfOfficeReplyFromAnAgentIsIgnoredWithoutANotice(): void
    {
        $this->boot();

        $body = $this->deliver(
            $this->agentAddress(),
            text: 'I am out of the office until Monday.',
            authentication: null,
            headers: [['Name' => 'Auto-Submitted', 'Value' => 'auto-replied']],
        );

        self::assertSame('skipped', $body['status']);
        self::assertCount(0, $this->replies());
        self::assertSame(1, $this->ticketCount());
        self::assertSame([], $this->mail());
    }

    public function testRejectionNoticesAreRateLimitedPerPerson(): void
    {
        $this->boot();

        $notices = 0;
        foreach (range(1, 5) as $i) {
            $this->assertRejected($this->deliver($this->agentAddress(), from: "spoof{$i}@evil.test"), 'sender_mismatch');
            $notices += \count($this->mail());
        }

        self::assertSame(3, $notices);
    }

    public function testNoRejectionNoticeIsSentWhenNoticesAreTurnedOff(): void
    {
        $this->boot();
        $this->setting(InboundEmailSettings::AGENT_REPLIES_NOTIFY_ON_REJECTION, '0');

        $this->assertRejected($this->deliver($this->agentAddress(), from: 'x@evil.test'), 'sender_mismatch');
        self::assertSame([], $this->mail());
    }

    public function testAnAgentAddressTakesTodaysPathWhileTheFeatureIsOff(): void
    {
        $this->boot(agentReplies: ['enabled' => false]);

        $body = $this->deliver($this->agentAddress());

        // Exactly as before this feature: an unrecognised address opens a ticket.
        self::assertSame('created', $body['status']);
        self::assertArrayNotHasKey('reason', $body);
        self::assertSame(2, $this->ticketCount());
        self::assertCount(0, $this->replies());
    }

    public function testTheAdminSettingSwitchesAgentRepliesOnOverTheConfiguration(): void
    {
        $this->boot(agentReplies: ['enabled' => false]);
        $this->setting(InboundEmailSettings::AGENT_REPLIES_ENABLED, '1');

        self::assertSame('matched', $this->deliver($this->agentAddress())['status']);
        self::assertCount(1, $this->replies());
    }

    public function testAResolvedTicketStaysResolvedAfterAnAgentReplyByDefault(): void
    {
        $this->boot();
        $this->ticket->setStatus(Ticket::STATUS_RESOLVED);
        static::entityManager()->flush();

        $this->deliver($this->agentAddress());

        static::entityManager()->clear();
        self::assertSame(Ticket::STATUS_RESOLVED, static::entityManager()->getRepository(Ticket::class)->find($this->ticket->getId())?->getStatus());
    }

    public function testProviderHostedAttachmentsAreHandedBackForTheAgentReply(): void
    {
        $this->boot();

        $body = $this->deliver($this->agentAddress(), attachments: [['Name' => 'label.pdf', 'ContentType' => 'application/pdf', 'ContentLength' => 9, 'ContentURL' => 'https://files.example.test/label.pdf']]);

        self::assertSame('matched', $body['status']);
        self::assertSame('label.pdf', $body['pending_attachment_downloads'][0]['name'] ?? null);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function assertRejected(array $body, string $reason): void
    {
        self::assertSame('rejected', $body['status']);
        self::assertSame($reason, $body['reason']);
        self::assertNull($body['reply_id']);
        self::assertCount(0, $this->replies());
        self::assertSame(1, $this->ticketCount());
    }

    private function agentAddress(): string
    {
        return (string) MessageIdUtil::buildAgentReplyTo((int) $this->ticket->getId(), (int) $this->agent->getId(), self::SECRET, self::DOMAIN);
    }

    private function setting(string $key, string $value): void
    {
        static::getContainer()->get(SettingsService::class)->set($key, $value);
    }

    /**
     * @param list<string> $roles
     */
    private function user(string $email, bool $agent = false, array $roles = []): TestUser
    {
        $user = new TestUser($email, $roles);
        $em = static::getContainer()->get('doctrine')->getManagerForClass(TestUser::class);
        $em->persist($user);
        $em->flush();
        if ($agent) {
            static::entityManager()->persist((new AgentProfile())->setUserId((int) $user->getId()));
            static::entityManager()->flush();
        }

        return $user;
    }

    /**
     * @return list<Reply>
     */
    private function replies(): array
    {
        return array_values(static::entityManager()->getRepository(Reply::class)->findBy(['ticket' => $this->ticket->getId()]));
    }

    private function ticketCount(): int
    {
        return static::entityManager()->getRepository(Ticket::class)->count([]);
    }

    /**
     * Messages sent while the last request ran (the kernel resets the mail
     * log at the start of each request after the first).
     *
     * @return list<Email>
     */
    private function mail(): array
    {
        return array_values(array_filter(self::getMailerMessages(), static fn (object $m): bool => $m instanceof Email));
    }

    /**
     * @param list<Email> $mail
     *
     * @return list<string>
     */
    private static function recipients(array $mail): array
    {
        return array_map(static fn (Email $email): string => $email->getTo()[0]->getAddress(), $mail);
    }

    /**
     * @param list<array{Name: string, Value: string}> $headers
     * @param list<array<string, mixed>>               $attachments
     *
     * @return array<string, mixed>
     */
    private function deliver(
        string $to,
        string $from = 'dana@example.com',
        string $text = 'The replacement ships Monday.',
        string $html = '',
        ?string $authentication = self::DMARC_PASS,
        array $headers = [],
        array $attachments = [],
    ): array {
        if (null !== $authentication) {
            array_unshift($headers, ['Name' => 'Authentication-Results', 'Value' => $authentication]);
        }
        $headers[] = ['Name' => 'Message-ID', 'Value' => '<'.bin2hex(random_bytes(8)).'@mail.client>'];

        return $this->post('postmark', [
            'FromName' => 'Dana Agent',
            'MessageID' => bin2hex(random_bytes(8)),
            'FromFull' => ['Email' => $from, 'Name' => 'Dana Agent'],
            'To' => $to,
            'ToFull' => [['Email' => $to, 'Name' => '']],
            'OriginalRecipient' => $to,
            'Subject' => 'RE: [ESC-00042] Printer on fire',
            'TextBody' => $text,
            'HtmlBody' => $html,
            'Headers' => $headers,
            'Attachments' => $attachments,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     */
    private function post(string $adapter, array $payload): array
    {
        $this->client->request('POST', self::WEBHOOK.'?adapter='.$adapter, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_ESCALATED_INBOUND_SECRET' => self::SECRET,
        ], (string) json_encode($payload));

        self::assertResponseStatusCodeSame(202);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }
}
