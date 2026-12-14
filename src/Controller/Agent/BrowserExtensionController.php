<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Agent;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Controller\UiController;
use Escalated\Symfony\Entity\ApiToken;
use Escalated\Symfony\Entity\ExtensionCode;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Escalated\Symfony\Security\UserKeyResolver;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

#[Route('/agent', name: 'escalated.agent.extension.')]
class BrowserExtensionController extends UiController
{
    public function __construct(
        private readonly UiRendererInterface $renderer,
        private readonly EntityManagerInterface $em,
        private readonly UserKeyResolver $userKeys,
        private readonly string $extensionLoginUrl = '/login',
    ) {
    }

    #[Route('/connect-extension', name: 'connect', methods: ['GET'])]
    #[Route('/connect-extension/approve', name: 'approve', methods: ['POST'])]
    #[Route('/connect-extension/deny', name: 'deny', methods: ['POST'])]
    public function connect(Request $request): Response
    {
        if (null === $this->getUser() && $request->isMethodSafe()) {
            $request->getSession()->set('_security.main.target_path', $request->getUri());

            return $this->redirect($this->extensionLoginUrl.'?'.http_build_query(['return_to' => $request->getRequestUri()]));
        }
        $owner = $this->owner();
        // The subscriber validated the raw URI before any redirect.
        $params = $request->attributes->get('extension_params');
        $id = $request->attributes->get('extension_id');
        $uri = $params['redirect_uri'];
        $state = is_string($params['state'] ?? null) ? $params['state'] : '';
        $challenge = $params['code_challenge'] ?? null;
        $name = is_string($params['client_name'] ?? null) ? mb_substr($params['client_name'], 0, 64) : '';

        if ('' === $state || 'S256' !== ($params['code_challenge_method'] ?? null)
            || !is_string($challenge) || !preg_match('/\A[A-Za-z0-9_-]{43}\z/', $challenge)) {
            $result = ['error' => 'invalid_request'];
        } elseif ($request->isMethodSafe()) {
            return $this->renderer->render('Escalated/Agent/ConnectExtension', [
                'extension_id' => $id,
                'origin_host' => $id.'.chromiumapp.org',
                'client_name' => $name,
                'approve_url' => $this->generateUrl('escalated.agent.extension.approve'),
                'deny_url' => $this->generateUrl('escalated.agent.extension.deny'),
                'params' => [
                    'redirect_uri' => $uri, 'state' => $state, 'client_name' => $name,
                    'code_challenge_method' => 'S256', 'code_challenge' => $challenge,
                ],
            ]);
        } elseif ('escalated.agent.extension.approve' === $request->attributes->get('_route')) {
            $code = bin2hex(random_bytes(32));
            $this->em->persist(new ExtensionCode(hash('sha256', $code), $owner, $uri, $challenge, $id, $name));
            $this->em->flush();
            $result = ['code' => $code];
        } else {
            $result = ['error' => 'access_denied'];
        }
        if ('' !== $state) {
            $result['state'] = $state;
        }
        $url = $uri.'?'.http_build_query($result, '', '&', PHP_QUERY_RFC3986);

        return $request->headers->has('X-Inertia') ? new Response('', 409, ['X-Inertia-Location' => $url]) : $this->redirect($url);
    }

    #[Route('/browser-extensions', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $tokens = $this->em->getRepository(ApiToken::class)->findBy(
            ['userId' => $this->owner(), 'kind' => 'browser_extension'], ['id' => 'DESC'],
        );

        return $this->renderer->render('Escalated/Agent/BrowserExtensions', [
            'tokens' => array_map(static fn (ApiToken $token): array => [
                'id' => $token->getId(),
                'name' => $token->getName(),
                'extension_id' => $token->getExtensionId(),
                'created_at' => $token->getCreatedAt()->format(\DATE_ATOM),
                'last_used_at' => $token->getLastUsedAt()?->format(\DATE_ATOM),
                'expires_at' => $token->getExpiresAt()?->format(\DATE_ATOM),
            ], $tokens),
            'revoke_url_template' => $this->generateUrl('escalated.agent.extension.destroy', ['id' => '__ID__']),
        ]);
    }

    #[Route('/browser-extensions/{id}', name: 'destroy', methods: ['DELETE'])]
    public function destroy(int $id): Response
    {
        $token = $this->em->getRepository(ApiToken::class)->findOneBy(['userId' => $this->owner(), 'kind' => 'browser_extension', 'id' => $id]);
        if (null === $token) {
            throw $this->createNotFoundException();
        }
        $this->em->remove($token);
        $this->em->flush();

        return $this->redirectToRoute('escalated.agent.extension.index', [], 303);
    }

    private function owner(): string
    {
        $user = $this->getUser();
        $key = $user instanceof UserInterface ? $this->userKeys->resolve($user) : null;
        if (null === $key || !$this->isGranted('ESCALATED_AGENT')) {
            throw $this->createAccessDeniedException();
        }

        return (string) $key;
    }
}
