<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Api;

use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Event\TicketCustomActionTriggeredEvent;
use Escalated\Symfony\Rendering\TicketPresenter;
use Escalated\Symfony\Repository\TicketRepository;
use Escalated\Symfony\Security\EnsureAgentVoter;
use Escalated\Symfony\Security\TicketRequesterVoter;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\CustomFieldService;
use Escalated\Symfony\Service\SatisfactionRatingService;
use Escalated\Symfony\Service\TicketActionRegistry;
use Escalated\Symfony\Service\TicketService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\SerializerInterface;

#[Route('/api/v1/tickets', name: 'escalated.api.tickets.')]
class TicketController extends AbstractController
{
    public function __construct(
        private readonly TicketService $ticketService,
        private readonly SerializerInterface $serializer,
        private readonly TicketActionRegistry $ticketActions,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly SatisfactionRatingService $satisfactionRatings,
        private readonly TicketPresenter $presenter,
        private readonly TicketRepository $repository,
        private readonly UserKeyResolver $keys,
        private readonly ?CustomFieldService $customFields = null,
    ) {
    }

    /**
     * Serializes the visible custom actions for a ticket, adding url + method.
     *
     * @return array<int, array<string, mixed>>
     */
    private function customActionsForTicket(Ticket $ticket, mixed $user): array
    {
        return array_map(
            fn (array $action): array => array_merge($action, [
                'url' => $this->generateUrl('escalated.api.tickets.custom-action', [
                    'reference' => $ticket->getReference(),
                    'actionKey' => $action['key'],
                ]),
                'method' => 'post',
            ]),
            $this->ticketActions->forTicket($ticket, $user),
        );
    }

    /**
     * The ticket detail payload, with its custom field values.
     *
     * @return array<string, mixed>
     */
    private function detail(Ticket $ticket): array
    {
        $data = json_decode($this->serializer->serialize($ticket, 'json', ['groups' => 'ticket:detail']), true);
        $data = $this->present($ticket, true) + (is_array($data) ? $data : []);
        if (null !== $this->customFields) {
            $data['custom_fields'] = $this->customFields->forTicket($ticket);
        }

        return $data;
    }

    /**
     * @param array<string, string> $errors
     */
    private function customFieldErrors(array $errors): JsonResponse
    {
        return $this->json(['error' => reset($errors), 'message' => reset($errors), 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    private function present(Ticket $ticket, bool $detail = false): array
    {
        $data = $detail ? $this->presenter->detail($ticket) : $this->presenter->row($ticket);
        $data['ticket_type'] ??= 'question';
        $data['status_label'] = ucfirst(str_replace('_', ' ', $ticket->getStatus()));
        $data['priority_label'] = ucfirst($ticket->getPriority());
        $data['sla_breached'] = $ticket->isSlaFirstResponseBreached() || $ticket->isSlaResolutionBreached();
        $data['last_customer_reply_at'] = $ticket->getLastCustomerActivityAt()?->format(DATE_ATOM);
        if ($detail) {
            $data['channel'] ??= 'web';
            $data['metadata'] = $ticket->getMetadata();
            $data['external_reference'] = $data['metadata']['external_reference'] ?? null;
            $data['requester']['kind'] = $ticket->getContact() ? 'contact' : ($ticket->isGuest() ? 'guest' : 'user');
            $data['requester']['id'] = $ticket->getContact()?->getId() ?? $ticket->getRequesterId();
            $data['followers_count'] = $this->presenter->followersCount($ticket);
            $data['is_following'] = $this->presenter->isFollowing($ticket, $this->keys->resolve($this->getUser()));
            $data['sla'] = ['first_response_at' => $data['first_response_at'], 'first_response_due_at' => $data['first_response_due_at'], 'resolution_due_at' => $data['resolution_due_at'], 'first_response_breached' => $data['sla_first_response_breached'], 'resolution_breached' => $data['sla_resolution_breached']];
        }

        return $data;
    }

    /**
     * The first field that the ticket cannot hold, such as a list for the subject.
     *
     * @param array<string, mixed> $data
     */
    private function wrongField(array $data): ?string
    {
        foreach (['subject', 'description', 'priority', 'ticket_type', 'channel', 'requester_class', 'guest_name', 'guest_email'] as $field) {
            if (isset($data[$field]) && !\is_string($data[$field])) {
                return $field;
            }
        }
        if (isset($data['requester_id']) && !UserKeyResolver::isKey($data['requester_id'])) {
            return 'requester_id';
        }
        $department = $data['department_id'] ?? null;
        if (null !== $department && (\is_bool($department) || false === filter_var($department, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]))) {
            return 'department_id';
        }
        if (isset($data['metadata']) && !\is_array($data['metadata'])) {
            return 'metadata';
        }

        return mb_strlen($data['subject'] ?? '') > 255 ? 'subject' : null;
    }

    private function invalid(string $key, string $message = 'Invalid value.'): JsonResponse
    {
        return $this->json(['message' => $message, 'error' => $message, 'errors' => [$key => [$message]]], 422);
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        $params = $request->query->all();
        foreach (['page' => 2147483647, 'per_page' => 100] as $key => $limit) {
            if (isset($params[$key]) && false === filter_var($params[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $limit]])) {
                return $this->invalid($key);
            }
        }
        $page = (int) ($params['page'] ?? 1);
        $size = (int) ($params['per_page'] ?? 15);
        $query = $this->repository->createFilteredQueryBuilder($params);
        if (filter_var($params['open'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->andWhere('t.status NOT IN (:solved)')->setParameter('solved', ['closed', 'resolved']);
        }
        if (filter_var($params['unassigned'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->andWhere('t.assignedTo IS NULL');
        }
        if (isset($params['updated_since'])) {
            if (!is_string($params['updated_since']) || !preg_match('/^\d{4}-\d\d-\d\dT/', $params['updated_since'])) {
                return $this->invalid('updated_since');
            }
            try {
                $since = new \DateTimeImmutable($params['updated_since']);
            } catch (\Exception) {
                return $this->invalid('updated_since');
            }
            $query->andWhere('t.updatedAt >= :since')->setParameter('since', $since->setTimezone(new \DateTimeZone('UTC')));
        }
        $total = (int) (clone $query)->resetDQLPart('orderBy')->select('COUNT(DISTINCT t.id)')->getQuery()->getSingleScalarResult();
        $tickets = $query->addOrderBy('t.id', 'DESC')->setFirstResult(($page - 1) * $size)->setMaxResults($size)->getQuery()->getResult();

        return $this->json(['data' => array_map(fn ($t) => $this->present($t) + json_decode($this->serializer->serialize($t, 'json', ['groups' => 'ticket:list']), true), $tickets),
            'meta' => ['current_page' => $page, 'per_page' => $size, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $size))]]);
    }

    #[Route('/{reference}', name: 'show', methods: ['GET'])]
    public function show(string $reference): JsonResponse
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        $ticket = $this->ticketService->find($reference);
        if (null === $ticket) {
            return $this->json(['message' => 'Ticket not found.', 'error' => 'Ticket not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = $this->detail($ticket);
        $data['custom_actions'] = $this->customActionsForTicket($ticket, $this->getUser());

        return $this->json(['data' => $data]);
    }

    #[Route('/{reference}/actions/{actionKey}', name: 'custom-action', methods: ['POST'])]
    public function customAction(string $reference, string $actionKey, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        $ticket = $this->ticketService->find($reference);
        if (null === $ticket) {
            return $this->json(['message' => 'Ticket not found.', 'error' => 'Ticket not found.'], Response::HTTP_NOT_FOUND);
        }

        $user = $this->getUser();
        $action = $this->ticketActions->find($actionKey);

        if (null === $action || !$action->isVisible($ticket, $user)) {
            return $this->json(['error' => 'Custom action not found.'], Response::HTTP_NOT_FOUND);
        }
        if (!$action->isEnabled($ticket, $user)) {
            return $this->json(['error' => 'Custom action is not enabled.'], Response::HTTP_FORBIDDEN);
        }

        $payload = json_decode($request->getContent(), true)['payload'] ?? [];

        $this->dispatcher->dispatch(new TicketCustomActionTriggeredEvent(
            $ticket,
            $action->getKey(),
            $user->getUserIdentifier(),
            is_array($payload) ? $payload : [],
            $action->getMetadata($ticket, $user),
        ));

        return $this->json([
            'message' => 'Custom action dispatched.',
            'action' => $action->getKey(),
        ]);
    }

    #[Route('', name: 'store', methods: ['POST'])]
    public function store(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        $data = json_decode($request->getContent(), true);
        $data = \is_array($data) ? $data : [];
        $custom = $this->customFields?->validateTicketInput($data, true) ?? ['errors' => [], 'values' => []];
        if ([] !== $custom['errors']) {
            return $this->customFieldErrors($custom['errors']);
        }
        unset($data['custom_fields']);
        if (!isset($data['subject'])) {
            return $this->invalid('subject', 'The subject field is required.');
        }
        if (null !== $field = $this->wrongField($data)) {
            return $this->invalid($field);
        }

        try {
            $ticket = $this->ticketService->create($data);
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $this->customFields?->saveForTicket($ticket, $custom['values']);

        return $this->json([
            'data' => $this->detail($ticket),
        ], Response::HTTP_CREATED);
    }

    #[Route('/{reference}', name: 'update', methods: ['PATCH'])]
    public function update(string $reference, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        $ticket = $this->ticketService->find($reference);
        if (null === $ticket) {
            return $this->json(['message' => 'Ticket not found.', 'error' => 'Ticket not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true);
        $data = \is_array($data) ? $data : [];
        $custom = $this->customFields?->validateTicketInput($data, false) ?? ['errors' => [], 'values' => []];
        if ([] !== $custom['errors']) {
            return $this->customFieldErrors($custom['errors']);
        }
        unset($data['custom_fields']);
        if (null !== $field = $this->wrongField($data)) {
            return $this->invalid($field);
        }
        $ticket = $this->ticketService->update($ticket, $data);
        $this->customFields?->saveForTicket($ticket, $custom['values']);

        return $this->json([
            'data' => $this->detail($ticket),
        ]);
    }

    #[Route('/{reference}/rating', name: 'rating', methods: ['POST'])]
    public function rate(string $reference, Request $request): JsonResponse
    {
        $ticket = $this->ticketService->find($reference);
        if (null === $ticket) {
            return $this->json(['message' => 'Ticket not found.', 'error' => 'Ticket not found.'], Response::HTTP_NOT_FOUND);
        }

        // Agents, or the customer who raised the ticket (Laravel's mobile API
        // rates as the requester only).
        if (!$this->isGranted(EnsureAgentVoter::ATTRIBUTE) && !$this->isGranted(TicketRequesterVoter::ATTRIBUTE, $ticket)) {
            throw $this->createAccessDeniedException();
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $user = $this->getUser();
        $rating = $data['rating'] ?? null;
        $comment = $data['comment'] ?? null;
        if (null !== $comment && !\is_string($comment)) {
            return $this->invalid('comment');
        }

        try {
            $rating = $this->satisfactionRatings->rate(
                $ticket,
                is_numeric($rating) ? (int) $rating : 0,
                '' !== $comment ? $comment : null,
                null !== $user ? $user::class : null,
                null !== $user ? $user->getUserIdentifier() : null,
            );
        } catch (\InvalidArgumentException $e) {
            return $this->json(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'data' => [
                'id' => $rating->getId(),
                'rating' => $rating->getRating(),
                'comment' => $rating->getComment(),
                'created_at' => $rating->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ],
        ], Response::HTTP_CREATED);
    }

    #[Route('/{reference}/status', name: 'status', methods: ['POST', 'PATCH'])]
    public function changeStatus(string $reference, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        $ticket = $this->ticketService->find($reference);
        if (null === $ticket) {
            return $this->json(['message' => 'Ticket not found.', 'error' => 'Ticket not found.'], Response::HTTP_NOT_FOUND);
        }

        $data = json_decode($request->getContent(), true) ?? [];
        $newStatus = $data['status'] ?? null;

        if (!is_string($newStatus) || '' === $newStatus) {
            return $this->invalid('status', 'Status is required.');
        }

        try {
            if (($ticket->getCustomStatus()?->getSlug() ?? $ticket->getStatus()) !== $newStatus) {
                $ticket = $this->ticketService->changeStatus($ticket, $newStatus, $this->keys->require($this->getUser()));
            }
        } catch (\InvalidArgumentException $e) {
            return $this->invalid('status', $e->getMessage());
        }

        return $this->json(['data' => $this->detail($ticket), 'message' => 'Status updated.', 'status' => $newStatus]);
    }
}
