<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Macro;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Tag;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Repository\TicketStatusRepository;
use Escalated\Symfony\Security\RoutePermissions;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Security\UserPermissions;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * MacroService — agent-applied, manual one-click action bundles.
 *
 * Apply a macro to a ticket: looks up by id, runs each action in order
 * against the ticket. Per-action try/catch so one bad action does not
 * abort the rest.
 *
 * Distinct from AutomationRunner (admin time-based) and WorkflowEngine
 * (admin event-driven). See escalated-developer-context/domain-model/
 * workflows-automations-macros.md.
 */
class MacroService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?UserPermissions $permissions = null,
        private readonly ?TicketAccess $access = null,
    ) {
    }

    /**
     * Macros visible to a given agent: shared macros + macros they created.
     *
     * @return Macro[]
     */
    public function listForAgent(int|string|null $agentId): array
    {
        return $this->em->createQueryBuilder()
            ->select('m')
            ->from(Macro::class, 'm')
            ->where('m.isShared = :shared OR m.createdBy = :agent')
            ->setParameter('shared', true)
            ->setParameter('agent', $agentId)
            ->orderBy('m.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findById(int $id): ?Macro
    {
        return $this->em->getRepository(Macro::class)->find($id);
    }

    public function create(array $data): Macro
    {
        $macro = new Macro();
        $macro->setName($data['name'] ?? '');
        $macro->setDescription($data['description'] ?? null);
        $macro->setActions($data['actions'] ?? []);
        $macro->setIsShared($data['isShared'] ?? true);
        $macro->setCreatedBy($data['createdBy'] ?? null);

        $this->em->persist($macro);
        $this->em->flush();

        return $macro;
    }

    public function update(Macro $macro, array $data): Macro
    {
        if (isset($data['name'])) {
            $macro->setName($data['name']);
        }
        if (array_key_exists('description', $data)) {
            $macro->setDescription($data['description']);
        }
        if (isset($data['actions'])) {
            $macro->setActions($data['actions']);
        }
        if (isset($data['isShared'])) {
            $macro->setIsShared($data['isShared']);
        }

        $this->em->flush();

        return $macro;
    }

    public function delete(Macro $macro): void
    {
        $this->em->remove($macro);
        $this->em->flush();
    }

    /**
     * Whether the user may do everything the macro does, checked before any
     * of it is done.
     *
     * @throws AccessDeniedException     when they lack permission for one of
     *                                   its actions
     * @throws \InvalidArgumentException when it assigns the ticket to someone
     *                                   who cannot have it
     */
    public function authorize(Macro $macro, Ticket $ticket, UserInterface $user): void
    {
        foreach ($macro->getActions() as $action) {
            // Not an action; apply() passes over it too.
            if (!\is_array($action)) {
                continue;
            }
            if (\in_array($action['type'] ?? '', ['status', 'change_status', 'set_status'], true) && \is_scalar($action['value'] ?? null)) {
                // A custom status needs the permission of its built-in one.
                $action['value'] = TicketStatusRepository::builtInStatus($this->em, (string) $action['value']);
            }
            foreach (RoutePermissions::requiredForMacroAction($action) as $slug) {
                if (null !== $this->permissions && !$this->permissions->allows($user, $slug)) {
                    throw new AccessDeniedException('You do not have the required permission: '.$slug);
                }
            }
            $assignee = 'assign' === ($action['type'] ?? '') ? UserKeyResolver::normalize($action['value'] ?? null) : null;
            if (null !== $assignee) {
                $this->access?->assertAssignable($ticket, $assignee);
            }
        }
    }

    /**
     * Apply a macro to a ticket. Each action runs in order; per-action
     * failure is caught and logged so a bad action does not abort the
     * rest of the bundle.
     */
    public function apply(Macro $macro, Ticket $ticket, int|string $agentId): Ticket
    {
        foreach ($macro->getActions() as $action) {
            $type = $action['type'] ?? '';
            $value = $action['value'] ?? null;

            try {
                switch ($type) {
                    case 'change_status':
                    case 'status':
                    case 'set_status':
                        TicketStatusRepository::applyStatus($this->em, $ticket, (string) $value);
                        $this->em->flush();
                        break;
                    case 'change_priority':
                    case 'priority':
                    case 'set_priority':
                        $ticket->setPriority((string) $value);
                        $this->em->flush();
                        break;
                    case 'assign':
                        $ticket->setAssignedTo(UserKeyResolver::normalize($value));
                        $this->em->flush();
                        break;
                    case 'add_tag':
                        $tag = $this->em->getRepository(Tag::class)
                            ->findOneBy(['name' => (string) $value]);
                        if (null !== $tag && !$ticket->getTags()->contains($tag)) {
                            $ticket->getTags()->add($tag);
                            $this->em->flush();
                        }
                        break;

                    case 'reply':
                    case 'add_reply':
                        $this->createReply($ticket, $agentId, (string) $value, isInternal: false);
                        break;
                    case 'note':
                    case 'add_note':
                        $this->createReply($ticket, $agentId, (string) $value, isInternal: true);
                        break;
                    case 'insert_canned_reply':
                        // Frontend resolves the canned response body before
                        // POSTing; stored value is the resolved text.
                        $this->createReply($ticket, $agentId, (string) $value, isInternal: false);
                        break;
                        // Unknown action types skipped silently.
                }
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf(
                    'Macro #%d action %s on ticket #%d (agent %s) failed: %s',
                    $macro->getId() ?? 0,
                    $type,
                    $ticket->getId() ?? 0,
                    $agentId,
                    $e->getMessage()
                ));
            }
        }

        return $ticket;
    }

    private function createReply(Ticket $ticket, int|string $authorId, string $body, bool $isInternal): void
    {
        $reply = new Reply();
        $reply->setTicket($ticket);
        $reply->setAuthorId($authorId);
        $reply->setBody($body);
        $reply->setIsInternalNote($isInternal);
        $this->em->persist($reply);
        $this->em->flush();
    }
}
