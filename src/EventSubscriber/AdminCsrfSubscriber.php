<?php

declare(strict_types=1);

namespace Escalated\Symfony\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AdminCsrfSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly ?CsrfTokenManagerInterface $tokens = null)
    {
    }

    public static function getSubscribedEvents(): array
    {
        // After routing and the host firewall, before controller dispatch.
        return [KernelEvents::REQUEST => ['onRequest', 4]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || $request->isMethodSafe() || !str_starts_with((string) $request->attributes->get('_route'), 'escalated.admin.')) {
            return;
        }

        if (!$this->hasOriginProof($request)) {
            throw new AccessDeniedHttpException('Could not verify the origin of the admin request.');
        }
    }

    private function hasOriginProof(Request $request): bool
    {
        $site = $request->headers->get('Sec-Fetch-Site');
        if (null !== $site && '' !== $site) {
            return 'same-origin' === $site;
        }

        $target = $request->getSchemeAndHttpHost();
        $origin = $request->headers->get('Origin');
        if (null !== $origin && '' !== $origin) {
            return $origin === $target;
        }

        $referer = $request->headers->get('Referer');
        if (null !== $referer && '' !== $referer) {
            return $referer === $target || str_starts_with($referer, $target.'/');
        }

        $token = $request->headers->get('X-CSRF-TOKEN');

        return null !== $this->tokens && null !== $token && '' !== $token
            && $this->tokens->isTokenValid(new CsrfToken('escalated.admin', $token));
    }
}
