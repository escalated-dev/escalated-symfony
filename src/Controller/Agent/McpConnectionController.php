<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Agent;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Controller\UiController;
use Escalated\Symfony\Entity\ApiToken;
use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\ApiTokenService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * "Connect an AI assistant" (Escalated/Agent/ConnectAiAssistant,
 * docs/mcp.md): the agent's own MCP tokens, as escalated-laravel's
 * Agent\McpConnectionController.
 *
 * Creating one answers JSON with the plain-text token, once: only its hash is
 * kept. The tokens are API tokens of kind `mcp` with the `agent` ability,
 * named "MCP: <name>", and work only on the MCP endpoint. Every route answers
 * 404 while MCP is off.
 */
#[Route('/agent/ai-assistants', name: 'escalated.agent.mcp.')]
class McpConnectionController extends UiController
{
    public const NAME_MAX = 64;

    /** Stands in for the token id while the revoke URL template is generated. */
    private const ID_PLACEHOLDER = 987654321;

    public function __construct(
        private readonly UiRendererInterface $renderer,
        private readonly McpSettings $settings,
        private readonly ApiTokenService $tokens,
        private readonly EntityManagerInterface $em,
        private readonly UserKeyResolver $userKeys,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $me = $this->guard();

        $tokens = $this->em->getRepository(ApiToken::class)->findBy(
            ['userId' => (string) $me, 'kind' => McpSettings::TOKEN_KIND],
            ['createdAt' => 'DESC', 'id' => 'DESC'],
        );

        return $this->renderer->render('Escalated/Agent/ConnectAiAssistant', [
            'mcp_url' => $this->settings->endpointUrl(),
            'tokens' => array_map(fn (ApiToken $token): array => $this->present($token), $tokens),
            'create_url' => $this->generateUrl('escalated.agent.mcp.tokens.store'),
            'revoke_url_template' => str_replace((string) self::ID_PLACEHOLDER, '__ID__', $this->generateUrl('escalated.agent.mcp.tokens.destroy', ['id' => self::ID_PLACEHOLDER])),
            'settings' => [
                'allow_customer_replies' => $this->settings->allowCustomerReplies(),
                'allow_ticket_updates' => $this->settings->allowTicketUpdates(),
            ],
        ]);
    }

    #[Route('/tokens', name: 'tokens.store', methods: ['POST'])]
    public function store(Request $request): JsonResponse
    {
        $me = $this->guard();

        $name = $this->payload($request)['name'] ?? null;
        $error = match (true) {
            !\is_string($name) || '' === trim($name) => 'The name field is required.',
            mb_strlen($name) > self::NAME_MAX => 'The name field must not be greater than '.self::NAME_MAX.' characters.',
            default => null,
        };
        if (null !== $error) {
            return new JsonResponse(['message' => $error, 'errors' => ['name' => [$error]]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        \assert(\is_string($name));

        $result = $this->tokens->createToken($me, McpSettings::TOKEN_NAME_PREFIX.trim($name), ['agent'], null, McpSettings::TOKEN_KIND);

        return new JsonResponse([
            'token' => $this->present($result['token']),
            'plain_text_token' => $result['plainTextToken'],
            'mcp_url' => $this->settings->endpointUrl(),
        ], Response::HTTP_CREATED, ['Cache-Control' => 'no-store']);
    }

    /** Another user's token, or one that is not an MCP token, is a 404. */
    #[Route('/tokens/{id}', name: 'tokens.destroy', requirements: ['id' => '\d+'], methods: ['DELETE'])]
    public function destroy(int $id, Request $request): Response
    {
        $me = $this->guard();

        $token = $this->em->getRepository(ApiToken::class)->findOneBy(['id' => $id, 'userId' => (string) $me, 'kind' => McpSettings::TOKEN_KIND]);
        if (!$token instanceof ApiToken) {
            throw $this->createNotFoundException();
        }
        $this->em->remove($token);
        $this->em->flush();

        if (!$request->headers->has('X-Inertia') && 'json' === $request->getPreferredFormat()) {
            return new JsonResponse(['message' => 'Token revoked.']);
        }

        return $this->back($request, 'escalated.agent.mcp.index');
    }

    /** 404 while MCP is off; agents only. Returns the agent's user key. */
    private function guard(): int|string
    {
        if (!$this->settings->enabled()) {
            throw $this->createNotFoundException();
        }
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $user = $this->getUser();
        $key = $user instanceof UserInterface ? $this->userKeys->resolve($user) : null;
        if (null === $key) {
            throw $this->createAccessDeniedException();
        }

        return $key;
    }

    /**
     * @return array{id: int|null, name: string, created_at: string, last_used_at: string|null, expires_at: string|null}
     */
    private function present(ApiToken $token): array
    {
        $name = $token->getName();

        return [
            'id' => $token->getId(),
            'name' => str_starts_with($name, McpSettings::TOKEN_NAME_PREFIX) ? substr($name, \strlen(McpSettings::TOKEN_NAME_PREFIX)) : $name,
            'created_at' => $token->getCreatedAt()->format(\DATE_ATOM),
            'last_used_at' => $token->getLastUsedAt()?->format(\DATE_ATOM),
            'expires_at' => $token->getExpiresAt()?->format(\DATE_ATOM),
        ];
    }
}
