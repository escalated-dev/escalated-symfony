<?php

declare(strict_types=1);

namespace Escalated\Symfony\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

final class ExtensionConsentSubscriber implements EventSubscriberInterface
{
    private const CSRF = 'escalated.extension.csrf';
    private const PREFIX = 'escalated.agent.extension.';

    public static function getSubscribedEvents(): array
    {
        // After routing, before the firewall or a second-factor redirect.
        return [KernelEvents::REQUEST => ['onRequest', 24], KernelEvents::RESPONSE => ['onResponse', 4]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = (string) $request->attributes->get('_route');
        if (!str_starts_with($route, self::PREFIX)) {
            return;
        }

        if (in_array($route, [self::PREFIX.'connect', self::PREFIX.'approve', self::PREFIX.'deny'], true)) {
            try {
                $params = $request->isMethodSafe() ? $request->query->all() : $request->getPayload()->all();
            } catch (\Symfony\Component\HttpFoundation\Exception\JsonException) {
                $params = [];
            }
            $uri = $params['redirect_uri'] ?? null;
            if (!is_string($uri) || !preg_match('~\Ahttps://([a-p]{32})\.chromiumapp\.org/\z~', $uri, $match)) {
                $event->setResponse(new Response('Invalid extension callback.', 400));

                return;
            }
            $request->attributes->set('extension_id', $match[1]);
            $request->attributes->set('extension_params', $params);
        }

        if (!$request->isMethodSafe()) {
            $expected = $request->hasSession() ? $request->getSession()->get(self::CSRF) : null;
            if (!is_string($expected) || !hash_equals($expected, (string) $request->headers->get('X-XSRF-TOKEN'))) {
                $event->setResponse(new Response('Invalid CSRF token.', 403));
            }
        }
    }

    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with((string) $request->attributes->get('_route'), self::PREFIX)) {
            return;
        }
        $response = $event->getResponse();
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'private, no-store');
        if ($request->isMethod('GET') && $response->isSuccessful() && $request->hasSession()) {
            $session = $request->getSession();
            $token = $session->get(self::CSRF) ?? bin2hex(random_bytes(32));
            $session->set(self::CSRF, $token);
            $response->headers->setCookie(Cookie::create('XSRF-TOKEN', $token)->withHttpOnly(false)->withSecure($request->isSecure()));
        }
    }
}
