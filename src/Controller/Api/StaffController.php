<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Department;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Rendering\TicketPresenter;
use Escalated\Symfony\Rendering\UserDirectory;
use Escalated\Symfony\Repository\TicketStatusRepository;
use Escalated\Symfony\Security\EnsureAdminVoter;
use Escalated\Symfony\Security\EnsureAgentVoter;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\AssignmentService;
use Escalated\Symfony\Service\CannedResponseService;
use Escalated\Symfony\Service\MacroService;
use Escalated\Symfony\Service\TicketService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/v1', name: 'escalated.api.')]
final class StaffController extends AbstractController
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly TicketService $tickets, private readonly TicketPresenter $presenter, private readonly UserDirectory $users, private readonly UserKeyResolver $keys, private readonly TicketAccess $access, private readonly AssignmentService $assignments, private readonly CannedResponseService $responses, private readonly MacroService $macros)
    {
    }

    private function actor(): int|string
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        return $this->keys->require($this->getUser());
    }

    private function ticket(string $reference): Ticket
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);

        return $this->tickets->find($reference) ?? throw $this->createNotFoundException();
    }

    private function invalid(string $key): JsonResponse
    {
        return $this->json(['message' => 'Validation failed.', 'errors' => [$key => ['Invalid value.']]], 422);
    }

    #[Route('/agents', name: 'resources.agents', methods: ['GET'])]
    public function agents(): JsonResponse
    {
        $this->actor();

        return $this->json(['data' => array_values($this->users->agents())]);
    }

    #[Route('/departments', name: 'resources.departments', methods: ['GET'])]
    public function departments(): JsonResponse
    {
        $this->actor();
        $rows = $this->em->getRepository(Department::class)->findBy(['isActive' => true]);

        return $this->json(['data' => array_map(static fn ($d) => ['id' => $d->getId(), 'name' => $d->getName(), 'description' => $d->getDescription(), 'is_active' => $d->isActive()], $rows)]);
    }

    #[Route('/canned-responses', name: 'resources.canned', methods: ['GET'])]
    public function canned(): JsonResponse
    {
        return $this->json(['data' => array_map(static fn ($c) => ['id' => $c->getId(), 'title' => $c->getTitle(), 'body' => $c->getBody()], $this->responses->listForAgent($this->actor()))]);
    }

    #[Route('/macros', name: 'resources.macros', methods: ['GET'])]
    public function macros(): JsonResponse
    {
        $data = [];
        foreach ($this->macros->listForAgent($this->actor()) as $m) {
            $actions = $m->getActions();
            foreach ($actions as $i => $action) {
                $actions[$i]['type'] = match ($action['type']) {
                    'change_priority','set_priority' => 'priority','set_status','change_status' => 'status','add_note' => 'note','add_reply' => 'reply',default => $action['type'],
                };
            }
            $data[] = ['id' => $m->getId(), 'name' => $m->getName(), 'actions' => $actions, 'order' => count($data)];
        }

        return $this->json(['data' => $data]);
    }

    #[Route('/tickets/{reference}/priority', name: 'tickets.priority', methods: ['PATCH'])]
    public function priority(string $reference, Request $request): JsonResponse
    {
        $ticket = $this->ticket($reference);
        $priority = $request->getPayload()->get('priority');
        if (!in_array($priority, ['low', 'medium', 'high', 'urgent', 'critical'], true)) {
            return $this->invalid('priority');
        }
        $this->tickets->changePriority($ticket, $priority, $this->actor());

        return $this->json(['message' => 'Priority updated.', 'priority' => $priority]);
    }

    #[Route('/tickets/{reference}/reply', name: 'tickets.reply', methods: ['POST'])]
    public function reply(string $reference, Request $request): JsonResponse
    {
        $ticket = $this->ticket($reference);
        $data = $request->getPayload()->all();
        if (!is_string($data['body'] ?? null) || '' === trim($data['body'])) {
            return $this->invalid('body');
        }
        $note = $data['is_internal_note'] ?? false;
        if (!is_bool($note)) {
            return $this->invalid('is_internal_note');
        }
        $reply = $this->tickets->addReply($ticket, $this->actor(), $data['body'], $note);

        return $this->json(['data' => $this->presenter->reply($ticket, $reply, true)], 201);
    }

    private function eligible(Ticket $ticket, mixed $candidate): int|string|null
    {
        foreach ($this->users->agents() as $user) {
            if ((is_string($candidate) || is_int($candidate)) && (string) $user['id'] === (string) $candidate && $this->access->canAssign($ticket, $user['id'])) {
                return $user['id'];
            }
        }

        return null;
    }

    #[Route('/tickets/{reference}/assign', name: 'tickets.assign', methods: ['POST'])]
    public function assign(string $reference, Request $request): JsonResponse
    {
        $ticket = $this->ticket($reference);
        $agent = $this->eligible($ticket, $request->getPayload()->get('agent_id'));
        if (null === $agent) {
            return $this->invalid('agent_id');
        }
        $this->assignments->assign($ticket, $agent, $this->actor());

        return $this->json(['message' => 'Ticket assigned.']);
    }

    #[Route('/tickets/{reference}/macro', name: 'tickets.macro', methods: ['POST'])]
    public function apply(string $reference, Request $request): JsonResponse
    {
        $ticket = $this->ticket($reference);
        $actor = $this->actor();
        $raw = $request->getPayload()->all()['macro_id'] ?? null;
        if (!is_int($raw) && !(is_string($raw) && ctype_digit($raw))) {
            return $this->invalid('macro_id');
        }
        $id = (int) $raw;
        foreach ($this->macros->listForAgent($actor) as $macro) {
            if ($macro->getId() !== $id) {
                continue;
            }
            $grants = $request->attributes->get('_staff_grants');
            foreach ($macro->getActions() as $action) {
                $required = match ($action['type']) {
                    'assign' => 'ticket.assign','add_note','note' => 'reply.create_internal','add_reply','reply','insert_canned_reply' => 'reply.create',
                    'status','change_status','set_status' => in_array(TicketStatusRepository::builtInStatus($this->em, (string) $action['value']), ['open', 'in_progress', 'waiting_on_customer', 'waiting_on_agent', 'escalated'], true) ? 'ticket.edit' : 'ticket.close',
                    default => 'ticket.edit',
                };
                if (null !== $grants && !in_array($required, $grants, true)) {
                    throw $this->createAccessDeniedException();
                }
                if ('assign' === $action['type'] && null === $this->eligible($ticket, $action['value'])) {
                    return $this->invalid('agent_id');
                }
            }
            $this->macros->apply($macro, $ticket, $actor);

            return $this->json(['message' => sprintf('Macro "%s" applied.', $macro->getName())]);
        }

        // Unknown, or neither shared nor the caller's: the same 404 either way.
        return $this->json(['message' => 'Macro not found.'], 404);
    }

    #[Route('/tickets/{reference}', name: 'tickets.delete', methods: ['DELETE'])]
    public function delete(string $reference, Request $request): JsonResponse
    {
        $token = $request->attributes->get('escalated_api_token');
        if (null !== $token && !EnsureAdminVoter::hasAdminRole($this->access->findUser($token->getUserId()))) {
            return $this->json(['message' => 'Forbidden.'], 403);
        }
        if (!$this->isGranted(EnsureAdminVoter::ATTRIBUTE)) {
            return $this->json(['message' => 'Forbidden.'], 403);
        }
        $ticket = $this->ticket($reference);
        $ticket->setDeletedAt(new \DateTimeImmutable());
        $this->em->flush();

        return $this->json(['message' => 'Ticket deleted.']);
    }
}
