<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp\Tools;

use Escalated\Symfony\Entity\Article;
use Escalated\Symfony\Mcp\McpTicketPresenter;
use Escalated\Symfony\Mcp\McpTool;
use Escalated\Symfony\Mcp\ToolException;
use Escalated\Symfony\Service\KnowledgeBaseService;
use Escalated\Symfony\Service\KnowledgeBaseSettings;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/** Published articles, found the way the agent panel's knowledge search finds them. */
class SearchKnowledgeBase extends McpTool
{
    public const DEFAULT_LIMIT = 5;

    public const MAX_LIMIT = 10;

    public function __construct(
        private readonly KnowledgeBaseService $articles,
        private readonly KnowledgeBaseSettings $settings,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function name(): string
    {
        return 'search_knowledge_base';
    }

    public function title(): string
    {
        return 'Search the knowledge base';
    }

    public function description(): string
    {
        return 'Search published knowledge base articles. Returns each match\'s title, public URL (when the help center is public) and a short excerpt.';
    }

    protected function properties(): array
    {
        return [
            'query' => ['type' => 'string', 'minLength' => 2, 'description' => 'Words to search for.'],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => self::MAX_LIMIT,
                'description' => 'How many articles to return (default '.self::DEFAULT_LIMIT.', at most '.self::MAX_LIMIT.').',
            ],
        ];
    }

    protected function required(): array
    {
        return ['query'];
    }

    protected function maxLengths(): array
    {
        return ['query' => 200];
    }

    public function permissionsFor(array $arguments): array
    {
        return ['kb.view'];
    }

    public function handle(array $arguments, UserInterface $user, int|string $userKey): array
    {
        if (!$this->settings->isEnabled()) {
            throw new ToolException('The knowledge base is turned off on this help desk.');
        }

        $results = array_map(fn (Article $article): array => [
            'id' => $article->getId(),
            'title' => $article->getTitle(),
            'url' => $this->url($article),
            'excerpt' => self::limit(preg_replace('/\s+/u', ' ', McpTicketPresenter::text((string) $article->getBody())) ?? '', 300),
        ], $this->articles->searchForAgents(trim($arguments['query']), (int) ($arguments['limit'] ?? self::DEFAULT_LIMIT)));

        return ['articles' => array_values($results), 'count' => \count($results)];
    }

    private function url(Article $article): ?string
    {
        if (!$this->settings->isPublicAccess()) {
            return null;
        }

        try {
            return $this->urls->generate('escalated.customer.kb.show', ['slug' => $article->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RoutingException) {
            return null;
        }
    }

    private static function limit(string $text, int $limit): string
    {
        return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, $limit)).'...';
    }
}
