<?php

declare(strict_types=1);

namespace Escalated\Symfony\EventSubscriber;

use Escalated\Symfony\Entity\ApiToken;
use Escalated\Symfony\Mcp\McpSettings;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Guards the MCP endpoint (docs/mcp.md), as escalated-laravel's
 * GuardMcpEndpoint middleware and the staff API rate limit:
 *
 * - 404 while the admin has not turned the MCP server on, so an install that
 *   never enables it has no endpoint that answers;
 * - 403 for a browser Origin that is neither the help desk's own nor listed
 *   in `escalated.mcp.allowed_origins` (the transport's DNS rebinding rule).
 *   Desktop and command-line clients send no Origin;
 * - 401 without a bearer token: a signed-in browser session does not reach
 *   the endpoint;
 * - 429 with Retry-After over `escalated.mcp.requests_per_minute` per token;
 * - every 401 gets `WWW-Authenticate: Bearer realm="escalated"`.
 */
final class McpEndpointSubscriber implements EventSubscriberInterface
{
    private const WINDOW_SECONDS = 60;

    /**
     * @param list<string> $allowedOrigins
     */
    public function __construct(
        private readonly McpSettings $settings,
        #[Autowire(service: 'escalated.mcp.cache')]
        private readonly CacheItemPoolInterface $cache,
        #[Autowire(param: 'escalated.mcp.allowed_origins')]
        private readonly array $allowedOrigins = [],
        #[Autowire(param: 'escalated.mcp.requests_per_minute')]
        private readonly int $requestsPerMinute = 60,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // After the router (32), before the firewall (8) and the token check (7).
            KernelEvents::REQUEST => [['guard', 9], ['throttle', 6]],
            KernelEvents::RESPONSE => ['challenge', 0],
        ];
    }

    public function guard(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isEndpoint($request)) {
            return;
        }

        if (!$this->settings->enabled()) {
            $event->setResponse(new JsonResponse(['message' => 'Not Found.'], Response::HTTP_NOT_FOUND));

            return;
        }

        $origin = $request->headers->get('Origin');
        if (null !== $origin && !$this->originAllowed($origin, $request)) {
            $event->setResponse(new JsonResponse(['message' => 'This origin may not use the MCP endpoint.'], Response::HTTP_FORBIDDEN));

            return;
        }

        if (!str_starts_with((string) $request->headers->get('Authorization', ''), 'Bearer ')) {
            $event->setResponse(new JsonResponse(['message' => 'Unauthenticated.'], Response::HTTP_UNAUTHORIZED));
        }
    }

    public function throttle(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isEndpoint($request)) {
            return;
        }

        $token = $request->attributes->get('escalated_api_token');
        if (!$token instanceof ApiToken) {
            return;
        }

        $now = time();
        $item = $this->cache->getItem('escalated_mcp_rate_'.$token->getId());
        $bucket = $item->isHit() ? $item->get() : null;
        if (!\is_array($bucket) || (int) ($bucket['reset'] ?? 0) <= $now) {
            $bucket = ['count' => 0, 'reset' => $now + self::WINDOW_SECONDS];
        }

        if ((int) $bucket['count'] >= max(1, $this->requestsPerMinute)) {
            $event->setResponse(new JsonResponse(
                ['message' => 'Too Many Attempts.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, (int) $bucket['reset'] - $now)],
            ));

            return;
        }

        $bucket['count'] = (int) $bucket['count'] + 1;
        $item->set($bucket);
        $item->expiresAfter(max(1, (int) $bucket['reset'] - $now));
        $this->cache->save($item);
    }

    public function challenge(ResponseEvent $event): void
    {
        $response = $event->getResponse();
        if ($event->isMainRequest() && self::isEndpoint($event->getRequest())
            && Response::HTTP_UNAUTHORIZED === $response->getStatusCode() && !$response->headers->has('WWW-Authenticate')) {
            $response->headers->set('WWW-Authenticate', 'Bearer realm="escalated"');
        }
    }

    private static function isEndpoint(Request $request): bool
    {
        return McpSettings::ENDPOINT_ROUTE === $request->attributes->get('_route');
    }

    private function originAllowed(string $origin, Request $request): bool
    {
        $origin = rtrim(strtolower($origin), '/');

        foreach ([$request->getSchemeAndHttpHost(), ...$this->allowedOrigins] as $candidate) {
            if (!\is_string($candidate) || '' === $candidate) {
                continue;
            }
            $parts = parse_url($candidate);
            if (!isset($parts['scheme'], $parts['host'])) {
                continue;
            }
            $normalised = strtolower($parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : ''));
            if ($normalised === $origin) {
                return true;
            }
        }

        return false;
    }
}
