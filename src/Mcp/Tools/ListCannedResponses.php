<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp\Tools;

use Escalated\Symfony\Entity\CannedResponse;
use Escalated\Symfony\Mcp\McpTicketPresenter;
use Escalated\Symfony\Mcp\McpTool;
use Symfony\Component\Security\Core\User\UserInterface;

/** The canned responses the agent may use: shared ones and their own. */
class ListCannedResponses extends McpTool
{
    public const LIMIT = 50;

    public function name(): string
    {
        return 'list_canned_responses';
    }

    public function title(): string
    {
        return 'List canned responses';
    }

    public function description(): string
    {
        return 'List the saved replies (canned responses) you can use, optionally matching a search term in the title or text. At most '.self::LIMIT.' are returned.';
    }

    protected function properties(): array
    {
        return [
            'search' => ['type' => 'string', 'description' => 'Words to match in the title or text.'],
        ];
    }

    protected function maxLengths(): array
    {
        return ['search' => 200];
    }

    public function handle(array $arguments, UserInterface $user, int|string $userKey): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('c')
            ->from(CannedResponse::class, 'c')
            ->where('c.isShared = :shared OR c.createdBy = :agent')
            ->setParameter('shared', true)
            ->setParameter('agent', $userKey);

        $search = trim((string) ($arguments['search'] ?? ''));
        if ('' !== $search) {
            $qb->andWhere("LOWER(c.title) LIKE :term ESCAPE '!' OR LOWER(c.body) LIKE :term ESCAPE '!'")
                ->setParameter('term', '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search)).'%');
        }

        /** @var list<CannedResponse> $responses */
        $responses = $qb->orderBy('c.title', 'ASC')->addOrderBy('c.id', 'ASC')->setMaxResults(self::LIMIT)->getQuery()->getResult();

        $results = array_map(static fn (CannedResponse $response): array => [
            'id' => $response->getId(),
            'title' => $response->getTitle(),
            'body' => McpTicketPresenter::text($response->getBody()),
        ], $responses);

        return ['canned_responses' => $results, 'count' => \count($results)];
    }
}
