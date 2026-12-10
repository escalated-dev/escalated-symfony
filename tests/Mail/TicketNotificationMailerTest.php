<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Mail;

use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Mail\BrandingSettings;
use Escalated\Symfony\Mail\MessageIdUtil;
use Escalated\Symfony\Mail\ThreadingHeadersService;
use Escalated\Symfony\Mail\TicketMailRecipient;
use Escalated\Symfony\Mail\TicketNotificationMailer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class TicketNotificationMailerTest extends TestCase
{
    private const DOMAIN = 'reply.example.test';
    private const SECRET = 'fixture-signing-secret';

    private function mailer(?string $from = null): TicketNotificationMailer
    {
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/templates', 'Escalated');

        return new TicketNotificationMailer(
            new ThreadingHeadersService(self::DOMAIN, self::SECRET),
            new Environment($loader, ['strict_variables' => true]),
            new BrandingSettings('Acme Support'),
            null,
            $from,
        );
    }

    private function ticket(): Ticket
    {
        $ticket = (new Ticket())
            ->setSubject('Printer on fire')
            ->setReference('ESC-00042')
            ->setDescription('<p>It is <b>smoking</b></p><script>alert(1)</script>')
            ->setPriority(Ticket::PRIORITY_HIGH);
        $id = new \ReflectionProperty(Ticket::class, 'id');
        $id->setValue($ticket, 42);

        return $ticket;
    }

    private function reply(Ticket $ticket, string $body, bool $note = false, int|string|null $author = 7, ?array $metadata = null): Reply
    {
        $reply = (new Reply())->setTicket($ticket)->setBody($body)->setIsInternalNote($note)->setType($note ? 'note' : 'reply')->setAuthorId($author);
        if (null !== $metadata) {
            $reply->setMetadata($metadata);
        }
        $id = new \ReflectionProperty(Reply::class, 'id');
        $id->setValue($reply, 9);

        return $reply;
    }

    private static function agent(): TicketMailRecipient
    {
        return new TicketMailRecipient('agent@example.test', 'Alice Agent', 21, true);
    }

    private static function guest(): TicketMailRecipient
    {
        return new TicketMailRecipient('guest@example.test', null, null, false);
    }

    private static function header(Email $email, string $name): ?string
    {
        return $email->getHeaders()->get($name)?->getBodyAsString();
    }

    public function testTheNewTicketMessageIsTheThreadRoot(): void
    {
        $email = $this->mailer()->build(TicketNotificationMailer::NEW_TICKET, $this->ticket(), self::agent(), 'https://app.test/t/ESC-00042');

        self::assertSame('[ESC-00042] New Ticket: Printer on fire', $email->getSubject());
        self::assertCount(1, $email->getTo());
        self::assertSame('agent@example.test', $email->getTo()[0]->getAddress());
        self::assertSame('<ticket-42@'.self::DOMAIN.'>', self::header($email, 'Message-ID'));
        self::assertNull($email->getHeaders()->get('In-Reply-To'));
        self::assertSame('auto-generated', self::header($email, 'Auto-Submitted'));
        self::assertSame(MessageIdUtil::buildReplyTo(42, self::SECRET, self::DOMAIN), $email->getReplyTo()[0]->getAddress());
        self::assertSame(42, MessageIdUtil::verifyReplyTo($email->getReplyTo()[0]->getAddress(), self::SECRET));

        $text = (string) $email->getTextBody();
        self::assertStringContainsString('Hi Alice Agent,', $text);
        self::assertStringContainsString('A new support ticket has been created.', $text);
        self::assertStringContainsString('Priority: High', $text);
        self::assertStringContainsString('It is smoking', $text);
        self::assertStringContainsString('View Ticket: https://app.test/t/ESC-00042', $text);
    }

    public function testTheRequesterIsThankedAndNotShownThePriority(): void
    {
        $email = $this->mailer()->build(TicketNotificationMailer::NEW_TICKET, $this->ticket(), self::guest());

        $text = (string) $email->getTextBody();
        self::assertStringContainsString('Hello,', $text);
        self::assertStringContainsString('We have received your request', $text);
        self::assertStringNotContainsString('Priority', $text);
        self::assertStringNotContainsString('View Ticket', $text);
    }

    public function testMessageMarkupIsNeverRendered(): void
    {
        $html = (string) $this->mailer()->build(TicketNotificationMailer::NEW_TICKET, $this->ticket(), self::agent())->getHtmlBody();

        self::assertStringNotContainsString('<script>', $html);
        self::assertStringNotContainsString('<b>smoking</b>', $html);
        self::assertStringContainsString('It is smoking', $html);
        self::assertStringContainsString('Acme Support', $html);
    }

    public function testAReplyCarriesItsOwnMessageIdAndIsAPersonsWords(): void
    {
        $ticket = $this->ticket();
        $email = $this->mailer('support@example.test')->build(TicketNotificationMailer::REPLY, $ticket, self::guest(), null, $this->reply($ticket, '<p>Try turning it off.</p>'), 'Alice Agent');

        self::assertSame('Re: [ESC-00042] Printer on fire', $email->getSubject());
        self::assertSame('<ticket-42-reply-9@'.self::DOMAIN.'>', self::header($email, 'Message-ID'));
        self::assertSame('<ticket-42@'.self::DOMAIN.'>', self::header($email, 'In-Reply-To'));
        self::assertSame('<ticket-42@'.self::DOMAIN.'>', self::header($email, 'References'));
        self::assertNull($email->getHeaders()->get('Auto-Submitted'));
        self::assertSame('support@example.test', $email->getFrom()[0]->getAddress());
        self::assertStringContainsString('A new reply has been added to your ticket.', (string) $email->getTextBody());
        self::assertStringContainsString('Try turning it off.', (string) $email->getTextBody());
    }

    public function testASystemReplyIsMarkedAutoGenerated(): void
    {
        $ticket = $this->ticket();
        $email = $this->mailer()->build(TicketNotificationMailer::REPLY, $ticket, self::guest(), null, $this->reply($ticket, 'Auto answer', author: null, metadata: ['workflow_id' => 3]));

        self::assertSame('auto-generated', self::header($email, 'Auto-Submitted'));
    }

    public function testAgentsAreToldWhoWroteAReplyOrNote(): void
    {
        $ticket = $this->ticket();
        $mailer = $this->mailer();

        self::assertStringContainsString('Bob added an internal note.', (string) $mailer->build(TicketNotificationMailer::REPLY, $ticket, self::agent(), null, $this->reply($ticket, 'Internal', true), 'Bob')->getTextBody());
        self::assertStringContainsString('The customer replied to the ticket.', (string) $mailer->build(TicketNotificationMailer::REPLY, $ticket, self::agent(), null, $this->reply($ticket, 'Help', author: null), null, true)->getTextBody());
        self::assertStringContainsString('Bob replied to the ticket.', (string) $mailer->build(TicketNotificationMailer::REPLY, $ticket, self::agent(), null, $this->reply($ticket, 'Done'), 'Bob')->getTextBody());
    }

    public function testAssignedAndStatusMessagesPointAtTheRoot(): void
    {
        $ticket = $this->ticket();
        $mailer = $this->mailer();

        $assigned = $mailer->build(TicketNotificationMailer::ASSIGNED, $ticket, self::agent());
        self::assertSame('[ESC-00042] Ticket Assigned to You', $assigned->getSubject());
        self::assertNull($assigned->getHeaders()->get('Message-ID'));
        self::assertSame('<ticket-42@'.self::DOMAIN.'>', self::header($assigned, 'In-Reply-To'));
        self::assertSame('auto-generated', self::header($assigned, 'Auto-Submitted'));

        $status = $mailer->build(TicketNotificationMailer::STATUS_CHANGED, $ticket, self::guest(), status: ['from' => 'Open', 'to' => 'Resolved']);
        self::assertSame('[ESC-00042] Status Updated: Resolved', $status->getSubject());
        self::assertStringContainsString("From: Open\nTo: Resolved", (string) $status->getTextBody());
        self::assertStringContainsString('The status of your ticket has been updated.', (string) $status->getTextBody());
        self::assertNotEmpty($status->getReplyTo());
    }

    public function testNoReplyToWithoutAnInboundSecret(): void
    {
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2).'/templates', 'Escalated');
        $mailer = new TicketNotificationMailer(new ThreadingHeadersService(self::DOMAIN), new Environment($loader), new BrandingSettings());

        self::assertSame([], $mailer->build(TicketNotificationMailer::ASSIGNED, $this->ticket(), self::agent())->getReplyTo());
        self::assertFalse($mailer->canSend());
        self::assertNull($mailer->send(TicketNotificationMailer::ASSIGNED, $this->ticket(), self::agent()));
    }

    public function testPlainText(): void
    {
        self::assertSame("One\nTwo & three", TicketNotificationMailer::plainText('<p>One</p><p>Two &amp; three</p>'));
        self::assertSame("a\nb", TicketNotificationMailer::plainText('a<br>b'));
    }
}
