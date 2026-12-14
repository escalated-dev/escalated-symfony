<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\ApiToken;
use Escalated\Symfony\Entity\ExtensionCode;
use Escalated\Symfony\Mcp\McpServer;
use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Rendering\UserDirectory;
use Escalated\Symfony\Security\EnsureAdminVoter;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Service\ApiTokenService;
use Escalated\Symfony\Service\GuestRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[Route('/api/v1', name: 'escalated.api.')]
class ExtensionAuthController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ApiTokenService $tokens,
        private readonly GuestRateLimiter $limiter,
        private readonly UserDirectory $users,
    ) {
    }

    #[Route('/meta', name: 'meta', methods: ['GET'])]
    public function meta(Request $request): Response
    {
        $response = $this->limit('meta', $request);
        if (null === $response) {
            $enabled = $this->getParameter('escalated.ui_enabled');
            $meta = [
                'backend' => 'symfony',
                'api_version' => '1.0',
                'features' => [...($enabled ? ['auth.exchange'] : []), 'auth.revoke', 'tickets.open_filter', 'tickets.updated_since', 'tickets.last_customer_reply_at', 'tickets.macro', 'canned_responses', 'macros'],
                'connect_url' => $enabled ? $this->generateUrl('escalated.agent.extension.connect', [], UrlGeneratorInterface::ABSOLUTE_URL) : null,
                'web_url_template' => $enabled ? $this->generateUrl('escalated.agent.tickets.index', [], UrlGeneratorInterface::ABSOLUTE_URL).'/{reference}' : null,
            ];
            if (null !== $this->current($request)) {
                $meta['backend_version'] = McpServer::version();
            }
            $response = new JsonResponse($meta);
        }
        $response->setVary('Authorization');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route('/auth/validate', name: 'auth.validate', methods: ['POST'])]
    public function validate(Request $request, TicketAccess $access): Response
    {
        $token = $request->attributes->get('escalated_api_token');
        if (!$token instanceof ApiToken) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');
        $id = $token->getUserId();
        $remaining = null;
        $wait = $this->limiter->attempt('staff_validate', (string) $token->getId(), $remaining);
        if (null !== $wait) {
            return new JsonResponse(['message' => 'Too many requests.'], 429, ['Retry-After' => (string) $wait]);
        }

        return new JsonResponse(['user' => $this->users->find($id) ?? ['id' => $id, 'name' => (string) $id, 'email' => null],
            'abilities' => $token->getAbilities(), 'is_agent' => true, 'is_admin' => $this->isGranted('ESCALATED_ADMIN') && EnsureAdminVoter::hasAdminRole($access->findUser($id)), 'token_name' => $token->getName(), 'expires_at' => $token->getExpiresAt()?->format(DATE_ATOM)], 200, ['X-RateLimit-Limit' => '60', 'X-RateLimit-Remaining' => (string) $remaining, 'Cache-Control' => 'no-store']);
    }

    #[Route('/auth/exchange', name: 'auth.exchange', methods: ['POST'])]
    public function exchange(Request $request): Response
    {
        if (!$this->getParameter('escalated.ui_enabled')) {
            throw $this->createNotFoundException();
        }
        if ($limited = $this->limit('exchange', $request)) {
            return $limited;
        }
        try {
            $params = $request->getPayload()->all();
        } catch (JsonException) {
            $params = [];
        }
        $errors = [];
        foreach (['code', 'redirect_uri', 'code_verifier'] as $field) {
            if (!is_string($params[$field] ?? null) || '' === $params[$field]) {
                $errors[$field] = ['Required string.'];
            }
        }
        if ($errors) {
            return new JsonResponse(['message' => 'Invalid input.', 'errors' => $errors], 422);
        }

        $result = $this->em->wrapInTransaction(fn () => $this->consume(hash('sha256', $params['code']), $params['redirect_uri'], $params['code_verifier']));

        return new JsonResponse($result ?? ['message' => 'Invalid or expired code.'], null === $result ? 400 : 200, ['Cache-Control' => 'no-store']);
    }

    private function consume(string $digest, string $uri, string $verifier): ?array
    {
        // Claim before reading. A racing exchange waits for the winner to
        // commit the token ID. Invalid proofs also commit the spent flag.
        $claimed = $this->em->createQueryBuilder()->update(ExtensionCode::class, 'c')
            ->set('c.used', 'true')->where('c.digest = :digest AND c.used = false')
            ->setParameter('digest', $digest)->getQuery()->execute();
        $code = $this->em->find(ExtensionCode::class, $digest);
        if (null === $code) {
            return null;
        }
        if (!$claimed) {
            if (null !== $code->tokenId && null !== ($token = $this->em->find(ApiToken::class, $code->tokenId))
                && 'browser_extension' === $token->getKind() && $token->getUserId() === $code->userId) {
                $this->em->remove($token);
            }

            return null;
        }
        if ($code->expiresAt <= new \DateTimeImmutable() || $uri !== $code->redirectUri
            || !preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier)
            || !hash_equals($code->challenge, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='))) {
            return null;
        }
        $name = 'Browser extension'.('' === $code->clientName ? '' : ' ('.$code->clientName.')');
        $issued = $this->tokens->createToken($code->userId, $name, ['agent'], null, 'browser_extension');
        $issued['token']->setExtensionId($code->extensionId);
        $code->tokenId = $issued['token']->getId();

        return [
            'token' => $issued['plainTextToken'], 'token_type' => 'Bearer', 'expires_at' => null,
            'user' => $this->users->find($code->userId) ?? ['id' => $code->userId, 'name' => '', 'email' => ''],
        ];
    }

    #[Route('/auth/revoke', name: 'auth.revoke', methods: ['POST'])]
    public function revoke(Request $request): Response
    {
        if ($limited = $this->limit('revoke', $request)) {
            return $limited;
        }
        $token = $this->current($request);
        if (null === $token) {
            return new JsonResponse(['message' => 'Unauthenticated.'], 401);
        }
        $this->em->remove($token);
        $this->em->flush();

        return new Response('', 204);
    }

    private function current(Request $request): ?ApiToken
    {
        $header = (string) $request->headers->get('Authorization');
        $token = str_starts_with($header, 'Bearer ') ? $this->tokens->findByPlainText(trim(substr($header, 7))) : null;

        return null === $token || $token->isExpired() || McpSettings::TOKEN_KIND === $token->getKind() ? null : $token;
    }

    private function limit(string $scope, Request $request): ?Response
    {
        $wait = $this->limiter->attempt('extension_'.$scope, (string) $request->getClientIp());

        return null === $wait ? null : new JsonResponse(['message' => 'Too many requests.'], 429, ['Retry-After' => (string) $wait]);
    }
}
