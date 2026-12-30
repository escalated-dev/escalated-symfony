<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Newsletter\Public;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Contact;
use Escalated\Symfony\Entity\Newsletter\Newsletter;
use Escalated\Symfony\Entity\Newsletter\NewsletterDelivery;
use Escalated\Symfony\Entity\Newsletter\NewsletterTemplate;
use Escalated\Symfony\Service\Newsletter\NewsletterRenderer;
use Escalated\Symfony\Service\Newsletter\NewsletterTracker;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/escalated/n', name: 'escalated.newsletters.public.')]
class NewsletterTrackingController extends AbstractController
{
    private const PIXEL_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p9sAAAAASUVORK5CYII=';

    public function __construct(
        private readonly NewsletterTracker $tracker,
        private readonly bool $enabled = false,
        private readonly ?NewsletterRenderer $renderer = null,
        private readonly ?EntityManagerInterface $em = null,
    ) {
    }

    #[Route('/o/{token}', name: 'open', requirements: ['token' => '[A-Za-z0-9._-]+'], methods: ['GET'])]
    public function open(string $token): Response
    {
        $this->abortUnlessEnabled();
        $this->tracker->recordOpen((string) preg_replace('/\.(gif|png|jpg)$/i', '', $token));

        return new Response((string) base64_decode(self::PIXEL_BASE64, true), Response::HTTP_OK, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    #[Route('/c/{token}', name: 'click', requirements: ['token' => '[A-Za-z0-9_-]+'], methods: ['GET'])]
    public function click(string $token, Request $request): Response
    {
        $this->abortUnlessEnabled();

        $query = $request->query->all();
        $encoded = \is_string($query['u'] ?? null) ? $query['u'] : '';
        $signature = \is_string($query['s'] ?? null) ? $query['s'] : '';
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        if (false === $decoded || !\is_string($decoded)) {
            return new Response('Bad request', Response::HTTP_BAD_REQUEST);
        }
        $scheme = strtolower((string) parse_url($decoded, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return new Response('Bad request', Response::HTTP_BAD_REQUEST);
        }

        if (!$this->isNewsletterLink($token, $decoded, $signature)) {
            return new Response('Bad request', Response::HTTP_BAD_REQUEST);
        }

        $this->tracker->recordClick($token, $decoded);

        return new RedirectResponse($decoded, Response::HTTP_FOUND);
    }

    /**
     * Whether the link may be followed: it is signed, or (mail sent before
     * links were signed) the newsletter that went out with this token
     * contains it and its template has not changed since.
     */
    private function isNewsletterLink(string $token, string $target, string $signature): bool
    {
        if (null === $this->renderer) {
            return false;
        }
        if ($this->renderer->isSignedLink($token, $target, $signature)) {
            return true;
        }

        $delivery = $this->em?->getRepository(NewsletterDelivery::class)->findOneBy(['trackingToken' => $token]);
        if (null === $delivery) {
            return false;
        }
        $newsletter = $this->em->find(Newsletter::class, $delivery->getNewsletterId());
        $contact = $this->em->find(Contact::class, $delivery->getContactId());
        if (null === $newsletter || null === $contact) {
            return false;
        }

        $template = $newsletter->getTemplateId() ? $this->em->find(NewsletterTemplate::class, $newsletter->getTemplateId()) : null;
        $templateData = null;
        if (null !== $template) {
            if (!$newsletter->getBodyMarkdown() && $template->getUpdatedAt() > ($delivery->getSentAt() ?? $delivery->getCreatedAt())) {
                return false;
            }
            $templateData = ['body_markdown' => $template->getBodyMarkdown(), 'theme' => $template->getTheme()];
        }

        return $this->renderer->linksTo($target, $delivery, $newsletter, $contact, $templateData);
    }

    private function abortUnlessEnabled(): void
    {
        if (!$this->enabled) {
            throw $this->createNotFoundException();
        }
    }
}
