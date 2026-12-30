<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Controller\Newsletter;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Escalated\Symfony\Controller\Newsletter\Public\NewsletterTrackingController;
use Escalated\Symfony\Entity\Contact;
use Escalated\Symfony\Entity\Newsletter\Newsletter;
use Escalated\Symfony\Entity\Newsletter\NewsletterDelivery;
use Escalated\Symfony\Service\Newsletter\NewsletterRenderer;
use Escalated\Symfony\Service\Newsletter\NewsletterTracker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

class NewsletterTrackingControllerTest extends TestCase
{
    public function testOpenPixelStripsImageExtensionAndAlwaysReturnsPng(): void
    {
        $tracker = $this->createMock(NewsletterTracker::class);
        $tracker->expects($this->once())->method('recordOpen')->with('abc123');
        $controller = new NewsletterTrackingController($tracker, true);

        $response = $controller->open('abc123.gif');

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode());
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame(68, strlen($response->getContent()));
    }

    public function testClickRejectsUnsafeDestinations(): void
    {
        $tracker = $this->createMock(NewsletterTracker::class);
        $tracker->expects($this->never())->method('recordClick');
        $controller = new NewsletterTrackingController($tracker, true);

        $response = $controller->click('abc123', new Request(['u' => rtrim(strtr(base64_encode('javascript:alert(1)'), '+/', '-_'), '=')]));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $response->getStatusCode());
    }

    public function testASignedLinkIsFollowedAndNoOtherAddressIs(): void
    {
        $delivery = (new NewsletterDelivery())->setTrackingToken('abc123');
        $newsletter = (new Newsletter())->setSubject('News')->setBodyMarkdown('body');
        $contact = new Contact();
        $renderer = $this->newsletterRenderer();
        $html = $renderer->render($delivery, $newsletter, $contact);
        self::assertSame(1, preg_match('#/escalated/n/c/abc123\?([^"]+)"#', $html, $link));
        parse_str(html_entity_decode($link[1]), $query);
        self::assertStringContainsString('href="https://example.test/path"', $renderer->render($delivery, $newsletter, $contact, directLinks: true));

        $tracker = $this->createMock(NewsletterTracker::class);
        $tracker->expects($this->once())->method('recordClick')->with('abc123', 'https://example.test/path');
        $controller = new NewsletterTrackingController($tracker, true, $renderer, $this->entityManager(null));

        $response = $controller->click('abc123', new Request($query));
        $this->assertSame(Response::HTTP_FOUND, $response->getStatusCode());
        $this->assertSame('https://example.test/path', $response->headers->get('Location'));

        // The signature is good for that link in that mail only.
        $this->assertSame(Response::HTTP_BAD_REQUEST, $controller->click('other', new Request($query))->getStatusCode());
        $query['u'] = self::encode('https://elsewhere.test/');
        $this->assertSame(Response::HTTP_BAD_REQUEST, $controller->click('abc123', new Request($query))->getStatusCode());
        $this->assertSame(Response::HTTP_BAD_REQUEST, $controller->click('abc123', new Request(['u' => ['x'], 's' => ['y']]))->getStatusCode());
    }

    public function testAnUnsignedLinkIsFollowedOnlyWhenItsNewsletterContainsIt(): void
    {
        $delivery = (new NewsletterDelivery())->setTrackingToken('abc123');
        $tracker = $this->createMock(NewsletterTracker::class);
        $tracker->expects($this->once())->method('recordClick')->with('abc123', 'https://example.test/path');
        $controller = new NewsletterTrackingController($tracker, true, $this->newsletterRenderer(), $this->entityManager($delivery));

        $response = $controller->click('abc123', new Request(['u' => self::encode('https://example.test/path')]));
        $this->assertSame('https://example.test/path', $response->headers->get('Location'));

        $this->assertSame(Response::HTTP_BAD_REQUEST, $controller->click('abc123', new Request(['u' => self::encode('https://elsewhere.test/')]))->getStatusCode());
    }

    private function newsletterRenderer(): NewsletterRenderer
    {
        $twig = new FilesystemLoader();
        $twig->addPath(\dirname(__DIR__, 3).'/templates/newsletter_themes', 'EscalatedNewsletter');

        return new NewsletterRenderer(
            new Environment($twig),
            'https://desk.test',
            markdownToHtml: static fn (string $md): string => '<p><a href="https://example.test/path">'.$md.'</a></p>',
            secret: 'secret',
        );
    }

    private function entityManager(?NewsletterDelivery $delivery): EntityManagerInterface
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturn($delivery);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);
        $em->method('find')->willReturnCallback(static fn (string $class): ?object => match ($class) {
            Newsletter::class => (new Newsletter())->setSubject('News')->setBodyMarkdown('body'),
            Contact::class => new Contact(),
            default => null,
        });

        return $em;
    }

    private static function encode(string $url): string
    {
        return rtrim(strtr(base64_encode($url), '+/', '-_'), '=');
    }
}
