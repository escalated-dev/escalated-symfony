<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service;

use Escalated\Symfony\Security\SecretSealer;
use Escalated\Symfony\Security\SsoException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Finishes a SAML sign-in only in the browser that started it, the port of
 * escalated-laravel's SsoHandoff.
 *
 * An identity provider answers with a cross-site POST, which carries no
 * SameSite=Lax cookie. So the ACS checks the answer and seals the identity
 * into a link, and the page behind that link, a GET with the cookies, signs in
 * only if this browser started the request the answer is for.
 *
 * Each started sign-in has a cookie of its own, named after its request ID, so
 * two tabs do not overwrite each other's. The cookies wait on the main request
 * and are sent with its response.
 */
class SsoHandoff implements EventSubscriberInterface
{
    /** Seconds the sealed link works. */
    public const LINK_TTL = 120;

    public const COOKIE_PREFIX = 'escalated_sso_';

    /** Sign-ins one browser may have open. */
    private const MAX_PENDING = 5;

    private const CONTEXT = 'escalated.sso.handoff.saml';

    private const COOKIES = '_escalated_sso_cookies';

    public function __construct(
        private readonly SecretSealer $sealer,
        private readonly SsoMessageIds $messageIds,
        private readonly RequestStack $requests,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    /** Note that this browser started the request with this ID. */
    public function start(string $id): void
    {
        $request = $this->requests->getMainRequest();
        if (null === $request) {
            return;
        }

        $pending = [];
        foreach ($request->cookies->keys() as $name) {
            if (str_starts_with((string) $name, self::COOKIE_PREFIX)) {
                $pending[(string) $name] = $this->expiry($request, (string) $name);
            }
        }
        asort($pending);
        foreach (\array_slice(array_keys($pending), 0, max(0, \count($pending) - self::MAX_PENDING + 1)) as $oldest) {
            $this->queue($request, Cookie::create($oldest, null, 1));
        }

        $expires = time() + SsoService::SAML_REQUEST_TTL + self::LINK_TTL;
        $this->queue($request, Cookie::create($this->cookieName($id), (string) $expires, $expires));
    }

    /** @param array{email: string, name: string, role: string} $identity */
    public function seal(string $id, array $identity): string
    {
        // The link has to fit in a URL. A role this long names none of ours.
        $identity['name'] = (string) preg_replace('/\A(.{0,255}).*\z/su', '$1', $identity['name']);
        $identity['role'] = \strlen($identity['role']) <= 255 ? $identity['role'] : '';

        return $this->sealer->seal(json_encode([
            'id' => $id,
            'expires' => time() + self::LINK_TTL,
            'identity' => $identity,
        ], \JSON_THROW_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_UNESCAPED_UNICODE), self::CONTEXT);
    }

    /**
     * The identity in a sealed link, once, in the browser that started the
     * sign-in.
     *
     * @return array{email: string, name: string, role: string}
     *
     * @throws SsoException
     */
    public function open(Request $request, string $sealed): array
    {
        $data = json_decode($this->sealer->open($sealed, self::CONTEXT) ?? '', true);
        if (!\is_array($data) || (int) ($data['expires'] ?? 0) < time()) {
            throw new SsoException('SSO refused: the sign-in link is not valid or has expired.');
        }

        $cookie = $this->cookieName((string) $data['id']);
        $expires = $this->expiry($request, $cookie);
        if ($expires < time()) {
            throw new SsoException('SSO refused: this browser did not start the sign-in.');
        }
        $this->queue($request, Cookie::create($cookie, null, 1));

        // Two requests can carry the same cookie, so it does not make this
        // single-use. The link itself stops working before this row expires.
        if (!$this->messageIds->claim('saml_handoff', hash('sha256', (string) $data['id']), (int) $data['expires'] + 1)) {
            throw new SsoException('SSO refused: the sign-in link was already used.');
        }

        return $data['identity'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        foreach ($event->getRequest()->attributes->get(self::COOKIES, []) as $cookie) {
            $event->getResponse()->headers->setCookie($cookie);
        }
    }

    private function queue(Request $request, Cookie $cookie): void
    {
        $request->attributes->set(self::COOKIES, [...$request->attributes->get(self::COOKIES, []), $cookie]);
    }

    private function expiry(Request $request, string $cookie): int
    {
        $value = $request->cookies->all()[$cookie] ?? null;

        return \is_string($value) && ctype_digit($value) ? (int) $value : 0;
    }

    private function cookieName(string $id): string
    {
        return self::COOKIE_PREFIX.substr(hash('sha256', self::CONTEXT.'|'.$id), 0, 32);
    }
}
