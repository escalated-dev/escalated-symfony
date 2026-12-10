<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp\Tools;

use Escalated\Symfony\Entity\Department;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Mcp\McpTicketPresenter;
use Escalated\Symfony\Mcp\McpTool;
use Escalated\Symfony\Mcp\ToolException;
use Escalated\Symfony\Repository\TicketRepository;
use Symfony\Component\Security\Core\User\UserInterface;

class ListTickets extends McpTool
{
    public const DEFAULT_LIMIT = 20;

    public const MAX_LIMIT = 50;

    public const STATUSES = [
        Ticket::STATUS_OPEN, Ticket::STATUS_IN_PROGRESS, Ticket::STATUS_WAITING_ON_CUSTOMER, Ticket::STATUS_WAITING_ON_AGENT,
        Ticket::STATUS_ESCALATED, Ticket::STATUS_RESOLVED, Ticket::STATUS_CLOSED, Ticket::STATUS_REOPENED,
        Ticket::STATUS_SNOOZED, Ticket::STATUS_LIVE,
    ];

    public function __construct(
        private readonly TicketRepository $tickets,
        private readonly McpTicketPresenter $presenter,
    ) {
    }

    public function name(): string
    {
        return 'list_tickets';
    }

    public function title(): string
    {
        return 'List tickets';
    }

    public function description(): string
    {
        return 'List support tickets you can see, most recently active first. Filter by status, by tickets assigned to you, unassigned tickets, department or a search term. Snoozed tickets are left out. Returns summaries; call get_ticket for the conversation.';
    }

    protected function properties(): array
    {
        return [
            'status' => ['type' => 'string', 'enum' => self::STATUSES, 'description' => 'Only tickets with this status.'],
            'assigned_to_me' => ['type' => 'boolean', 'description' => 'Only tickets assigned to you.'],
            'unassigned' => ['type' => 'boolean', 'description' => 'Only tickets with no assignee.'],
            'department' => ['type' => 'string', 'description' => 'Department name, slug or id.'],
            'search' => ['type' => 'string', 'description' => 'Words to match in the subject, reference or requester.'],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_LIMIT,
                'description' => 'How many tickets to return (default '.self::DEFAULT_LIMIT.', at most '.self::MAX_LIMIT.').',
            ],
        ];
    }

    public function handle(array $arguments, UserInterface $user, int|string $userKey): array
    {
        $limit = (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT);
        $filters = ['sort_by' => 'updatedAt', 'sort_dir' => 'DESC'];

        if (!empty($arguments['status'])) {
            $filters['status'] = $arguments['status'];
        }
        if (!empty($arguments['assigned_to_me'])) {
            $filters['assigned_to'] = $userKey;
        }
        if (isset($arguments['department']) && '' !== trim($arguments['department'])) {
            $filters['department_id'] = $this->departmentId(trim($arguments['department']));
        }

        $qb = $this->tickets->createFilteredQueryBuilder($filters);
        if (!empty($arguments['unassigned'])) {
            $qb->andWhere('t.assignedTo IS NULL');
        }
        if (empty($arguments['status'])) {
            $qb->andWhere('t.status <> :snoozed')->setParameter('snoozed', Ticket::STATUS_SNOOZED);
        }
        if (isset($arguments['search']) && '' !== trim($arguments['search'])) {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower(trim($arguments['search']))).'%';
            $qb->andWhere("LOWER(t.subject) LIKE :mcpSearch ESCAPE '!' OR LOWER(t.reference) LIKE :mcpSearch ESCAPE '!' OR LOWER(t.guestName) LIKE :mcpSearch ESCAPE '!' OR LOWER(t.guestEmail) LIKE :mcpSearch ESCAPE '!'")
                ->setParameter('mcpSearch', $term);
        }
        $qb->addOrderBy('t.id', 'DESC');

        $total = (int) (clone $qb)->select('COUNT(t.id)')->resetDQLPart('orderBy')->getQuery()->getSingleScalarResult();

        /** @var list<Ticket> $rows */
        $rows = $qb->setMaxResults($limit)->getQuery()->getResult();
        $tickets = array_map(fn (Ticket $ticket): array => $this->presenter->summary($ticket), $rows);

        return [
            'tickets' => $tickets,
            'count' => \count($tickets),
            'total' => $total,
            'has_more' => $total > \count($tickets),
        ];
    }

    /**
     * @throws ToolException
     */
    private function departmentId(string $department): int
    {
        $repository = $this->em->getRepository(Department::class);
        $match = $repository->findOneBy(['name' => $department])
            ?? $repository->findOneBy(['slug' => $department])
            ?? (ctype_digit($department) ? $repository->find((int) $department) : null);

        if (null === $match) {
            $match = $this->em->createQueryBuilder()
                ->select('d')->from(Department::class, 'd')
                ->where('LOWER(d.name) = :name')->setParameter('name', mb_strtolower($department))
                ->setMaxResults(1)->getQuery()->getOneOrNullResult();
        }

        if (!$match instanceof Department) {
            throw new ToolException("No department named \"{$department}\".");
        }

        return (int) $match->getId();
    }
}
