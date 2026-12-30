<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Admin;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\ApiToken;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Escalated\Symfony\Rendering\UserDirectory;
use Escalated\Symfony\Security\AccessFeatures;
use Escalated\Symfony\Security\EnsureAdminVoter;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Security\UserPermissions;
use Escalated\Symfony\Service\ApiTokenService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin CRUD over API tokens. The plaintext token is returned exactly once,
 * flashed back to the create request; only its hash is ever stored.
 *
 * Mirrors the ApiToken admin surface in escalated-laravel
 * (Http\Controllers\Admin\ApiTokenController).
 */
#[Route('/admin/api-tokens', name: 'escalated.admin.api_tokens.')]
class ApiTokenController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UiRendererInterface $renderer,
        private readonly ApiTokenService $service,
        private readonly ?UserDirectory $users = null,
        private readonly ?UserKeyResolver $userKeys = null,
        private readonly AccessFeatures $features = new AccessFeatures(),
        private readonly ?UserPermissions $permissions = null,
        private readonly ?TicketAccess $access = null,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $tokens = $this->em->getRepository(ApiToken::class)
            ->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC']);

        return $this->renderer->render('Escalated/Admin/ApiTokens/Index', [
            'tokens' => array_map([$this, 'serialize'], $tokens),
            // Token owners the page offers: the agents.
            'users' => null === $this->users ? [] : $this->users->agents(),
            // The JSON API is always mounted by this bundle.
            'api_enabled' => true,
        ]);
    }

    #[Route('', name: 'store', methods: ['POST'])]
    public function store(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $payload = $this->payload($request);

        $name = trim((string) ($payload['name'] ?? ''));
        if ('' === $name) {
            $this->addFlash('error', 'A token name is required.');

            return $this->redirectToRoute('escalated.admin.api_tokens.index');
        }

        $userId = $payload['user_id'] ?? $this->currentUserId();
        if (!\is_scalar($userId) || '' === (string) $userId) {
            $this->addFlash('error', 'A user is required.');

            return $this->redirectToRoute('escalated.admin.api_tokens.index');
        }

        $refusal = $this->refusalToActAs((string) $userId);
        if (null !== $refusal) {
            $this->addFlash('error', $refusal);

            return $this->redirectToRoute('escalated.admin.api_tokens.index');
        }

        $result = $this->service->createToken(
            (string) $userId,
            $name,
            $this->abilities($payload),
            $this->expiresAt($payload),
        );

        // The plaintext token is surfaced exactly once, mirroring Laravel's
        // `plain_text_token` flash payload.
        $this->addFlash('success', 'API token created.');
        $this->addFlash('plain_text_token', $result['plainTextToken']);

        return $this->redirectToRoute('escalated.admin.api_tokens.index');
    }

    #[Route('/{id}', name: 'update', methods: ['PATCH', 'PUT'])]
    public function update(int $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $payload = $this->payload($request);

        // Locked, so the abilities compared are the ones replaced.
        $refusal = $this->em->getConnection()->transactional(function () use ($id, $payload): ?string {
            $token = $this->em->find(ApiToken::class, $id, LockMode::PESSIMISTIC_WRITE);
            if (null === $token) {
                throw $this->createNotFoundException('API token not found.');
            }

            if (array_key_exists('abilities', $payload)) {
                // Adding abilities is as good as a new token; a rename or
                // fewer abilities needs no check.
                $abilities = $this->abilities($payload);
                $current = $token->getAbilities() ?? [];
                if (\in_array('admin', $current, true)) {
                    // ApiTokenAuthenticator gives an admin token both roles.
                    $current[] = 'agent';
                }
                if (!\in_array('*', $current, true) && [] !== array_diff($abilities, $current)) {
                    $refusal = $this->refusalToActAs($token->getUserId());
                    if (null !== $refusal) {
                        return $refusal;
                    }
                }
                $token->setAbilities($abilities);
            }
            if (isset($payload['name']) && '' !== trim((string) $payload['name'])) {
                $token->setName(trim((string) $payload['name']));
            }

            $this->em->flush();

            return null;
        });

        if (null !== $refusal) {
            $this->addFlash('error', $refusal);
        } else {
            $this->addFlash('success', 'Token updated.');
        }

        return $this->redirectToRoute('escalated.admin.api_tokens.index');
    }

    #[Route('/{id}', name: 'destroy', methods: ['DELETE'])]
    public function destroy(int $id): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $token = $this->em->getRepository(ApiToken::class)->find($id);
        if (null === $token) {
            throw $this->createNotFoundException('API token not found.');
        }

        $this->em->remove($token);
        $this->em->flush();

        $this->addFlash('success', 'Token revoked.');

        return $this->redirectToRoute('escalated.admin.api_tokens.index');
    }

    /**
     * A token acts as its owner, so the owner must be staff and, while roles
     * & permissions is on, hold no permission the signed-in admin lacks.
     *
     * @return string|null why the token is refused
     */
    private function refusalToActAs(string $ownerId): ?string
    {
        $owner = UserKeyResolver::normalize($ownerId);
        $self = $this->currentUserId();
        if (null === $owner || null === $self || !UserKeyResolver::isPossible($owner) || !$this->isStaff($owner, $self)) {
            return 'API tokens can only be given to staff.';
        }

        if (!$this->features->rolesPermissions()) {
            return null;
        }

        $held = fn (int|string $key): array => $this->permissions?->ofUserKey($key) ?? [];
        $missing = array_diff(['api_token.manage', ...$held($owner)], $held(UserKeyResolver::normalize($self) ?? $self));

        return null === $this->permissions || [] !== $missing ? 'This user has permissions you do not have.' : null;
    }

    private function isStaff(int|string $owner, string $self): bool
    {
        $user = (string) $owner === $self ? $this->getUser() : $this->access?->findUser($owner);

        return EnsureAdminVoter::hasAdminRole($user)
            || null !== $this->em->getRepository(AgentProfile::class)->findOneBy(['userId' => $owner]);
    }

    /** @return array<string, mixed> */
    private function payload(Request $request): array
    {
        if ('' !== ($json = (string) $request->getContent())
            && str_starts_with((string) $request->headers->get('Content-Type'), 'application/json')
        ) {
            $decoded = json_decode($json, true);
            if (\is_array($decoded)) {
                return $decoded;
            }
        }

        return $request->request->all();
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return string[]
     */
    private function abilities(array $payload): array
    {
        $raw = $payload['abilities'] ?? ['*'];
        if (!\is_array($raw)) {
            $raw = [$raw];
        }

        // Service re-sanitises; keep this permissive and let it enforce the set.
        return array_values(array_map('strval', $raw));
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function expiresAt(array $payload): ?\DateTimeImmutable
    {
        $days = $payload['expires_in_days'] ?? null;
        if (null === $days || '' === $days) {
            return null;
        }

        $days = (int) $days;
        if ($days <= 0) {
            return null;
        }

        return new \DateTimeImmutable(sprintf('+%d days', $days));
    }

    /**
     * The signed-in admin's user key: what ApiTokenAuthenticator hands back as
     * the token owner. getUserIdentifier() is the login name (usually the
     * email), not the key.
     */
    private function currentUserId(): ?string
    {
        $user = $this->getUser();
        if (null === $user) {
            return null;
        }
        $key = $this->userKeys?->resolve($user);

        return null === $key ? $user->getUserIdentifier() : (string) $key;
    }

    /** @return array<string, mixed> */
    private function serialize(ApiToken $token): array
    {
        return [
            'id' => $token->getId(),
            'name' => $token->getName(),
            'user_id' => $token->getUserId(),
            'user_name' => $this->users?->name($token->getUserId()),
            'user_email' => $this->users?->find($token->getUserId())['email'] ?? null,
            'abilities' => $token->getAbilities(),
            'kind' => $token->getKind(),
            'extension_id' => $token->getExtensionId(),
            'last_used_at' => $token->getLastUsedAt()?->format(\DateTimeInterface::ATOM),
            'last_used_ip' => $token->getLastUsedIp(),
            'expires_at' => $token->getExpiresAt()?->format(\DateTimeInterface::ATOM),
            'is_expired' => $token->isExpired(),
            'created_at' => $token->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ];
    }
}
