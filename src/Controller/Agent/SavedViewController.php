<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Agent;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\SavedView;
use Escalated\Symfony\Repository\SavedViewRepository;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\AgentInbox;
use Escalated\Symfony\Service\TicketListFilters;
use Escalated\Symfony\Service\TicketService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/agent/views', name: 'escalated.agent.views.')]
class SavedViewController extends AbstractController
{
    public function __construct(
        private readonly SavedViewRepository $viewRepository,
        private readonly TicketService $ticketService,
        private readonly EntityManagerInterface $em,
        private readonly UserKeyResolver $userKeys,
        private readonly AgentInbox $inbox,
    ) {
    }

    #[Route('', name: 'index', methods: ['GET'])]
    public function index(): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $userId = $this->userKeys->require($this->getUser());
        $views = $this->viewRepository->findForUser($userId);

        $data = array_map(fn (SavedView $v) => [
            'id' => $v->getId(),
            'name' => $v->getName(),
            'filters' => $v->getFilters(),
            'sort_by' => $v->getSortBy(),
            'sort_dir' => $v->getSortDir(),
            'is_shared' => $v->isShared(),
            'is_default' => $v->isDefault(),
            'position' => $v->getPosition(),
            'color' => $v->getColor(),
            'icon' => $v->getIcon(),
        ], $views);

        return $this->json(['data' => $data]);
    }

    #[Route('', name: 'store', methods: ['POST'])]
    public function store(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $data = $this->body($request);
        if (null !== $field = $this->wrongField($data)) {
            return $this->json(['error' => 'Invalid value.', 'errors' => [$field => ['Invalid value.']]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $userId = $this->userKeys->require($this->getUser());

        $view = new SavedView();
        $view->setName($data['name'] ?? 'Untitled View');
        $view->setUserId($userId);
        $view->setFilters($data['filters'] ?? []);
        $view->setSortBy($data['sort_by'] ?? null);
        $view->setSortDir($data['sort_dir'] ?? null);
        $view->setIsShared($data['is_shared'] ?? false);
        $view->setIsDefault($data['is_default'] ?? false);
        $view->setPosition($data['position'] ?? 0);
        $view->setColor($data['color'] ?? null);
        $view->setIcon($data['icon'] ?? null);

        $this->em->persist($view);
        $this->em->flush();

        return $this->json(['data' => ['id' => $view->getId(), 'name' => $view->getName()]], Response::HTTP_CREATED);
    }

    #[Route('/{id}', name: 'update', methods: ['PATCH'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $view = $this->viewRepository->find($id);
        if (null === $view) {
            return $this->json(['error' => 'View not found.'], Response::HTTP_NOT_FOUND);
        }

        $userId = $this->userKeys->require($this->getUser());
        if ($view->getUserId() !== $userId) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $data = $this->body($request);
        if (null !== $field = $this->wrongField($data)) {
            return $this->json(['error' => 'Invalid value.', 'errors' => [$field => ['Invalid value.']]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if (isset($data['name'])) {
            $view->setName($data['name']);
        }
        if (isset($data['filters'])) {
            $view->setFilters($data['filters']);
        }
        if (isset($data['sort_by'])) {
            $view->setSortBy($data['sort_by']);
        }
        if (isset($data['sort_dir'])) {
            $view->setSortDir($data['sort_dir']);
        }
        if (isset($data['is_shared'])) {
            $view->setIsShared($data['is_shared']);
        }
        if (isset($data['is_default'])) {
            $view->setIsDefault($data['is_default']);
        }
        if (isset($data['color'])) {
            $view->setColor($data['color']);
        }
        if (isset($data['icon'])) {
            $view->setIcon($data['icon']);
        }

        $this->em->flush();

        return $this->json(['data' => ['id' => $view->getId(), 'name' => $view->getName()]]);
    }

    #[Route('/{id}', name: 'delete', methods: ['DELETE'])]
    public function delete(int $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $view = $this->viewRepository->find($id);
        if (null === $view) {
            return $this->json(['error' => 'View not found.'], Response::HTTP_NOT_FOUND);
        }

        $userId = $this->userKeys->require($this->getUser());
        if ($view->getUserId() !== $userId) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $this->em->remove($view);
        $this->em->flush();

        return $this->json(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/reorder', name: 'reorder', methods: ['POST'])]
    public function reorder(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $data = json_decode($request->getContent(), true) ?? [];
        $order = $data['order'] ?? [];
        $userId = $this->userKeys->require($this->getUser());
        if (!\is_array($order) || $order !== array_filter($order, static fn ($id, $position): bool => self::fitsInteger($position) && (\is_int($id) || (\is_string($id) && ctype_digit($id))) && self::fitsInteger((int) $id), \ARRAY_FILTER_USE_BOTH)) {
            return $this->json(['error' => 'Invalid value.', 'errors' => ['order' => ['Invalid value.']]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        foreach ($order as $position => $viewId) {
            $view = $this->viewRepository->find($viewId);
            if (null !== $view && $view->getUserId() === $userId) {
                $view->setPosition($position);
            }
        }

        $this->em->flush();

        return $this->json(['success' => true]);
    }

    #[Route('/{id}/tickets', name: 'tickets', methods: ['GET'])]
    public function tickets(int $id): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $view = $this->viewRepository->find($id);
        if (null === $view) {
            return $this->json(['error' => 'View not found.'], Response::HTTP_NOT_FOUND);
        }

        $userId = $this->userKeys->require($this->getUser());
        if ($view->getUserId() !== $userId && !$view->isShared()) {
            return $this->json(['error' => 'Access denied.'], Response::HTTP_FORBIDDEN);
        }

        $tickets = $this->ticketService->list(TicketListFilters::usable($this->inbox->normaliseFilters($view->toQueryFilters(), $userId)));

        return $this->json(['data' => $tickets]);
    }

    /** Whether an INTEGER column can hold the value. */
    private static function fitsInteger(mixed $value): bool
    {
        return \is_int($value) && abs($value) <= 2147483647;
    }

    /**
     * The fields of a JSON object, or null for any other body.
     *
     * @return array<string, mixed>|null
     */
    private function body(Request $request): ?array
    {
        $json = (string) $request->getContent();

        return json_decode($json) instanceof \stdClass ? json_decode($json, true) : null;
    }

    /**
     * The first field that a view cannot hold, such as a list for the name,
     * or `body` when the JSON is not an object.
     *
     * @param array<string, mixed>|null $data
     */
    private function wrongField(?array $data): ?string
    {
        if (null === $data) {
            return 'body';
        }
        foreach (['name' => 255, 'sort_by' => 16, 'sort_dir' => 4, 'color' => 7, 'icon' => 32] as $field => $length) {
            if (isset($data[$field]) && (!\is_string($data[$field]) || mb_strlen($data[$field]) > $length)) {
                return $field;
            }
        }
        foreach (['filters' => 'is_array', 'is_shared' => 'is_bool', 'is_default' => 'is_bool', 'position' => self::fitsInteger(...)] as $field => $check) {
            if (isset($data[$field]) && !$check($data[$field])) {
                return $field;
            }
        }
        if (isset($data['filters']) && TicketListFilters::usable($data['filters']) !== $data['filters']) {
            return 'filters';
        }

        return null;
    }
}
