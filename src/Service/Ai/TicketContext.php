<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Article;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Rendering\TicketPresenter;
use Escalated\Symfony\Service\KnowledgeBaseService;
use Escalated\Symfony\Service\KnowledgeBaseSettings;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The ticket text an AI assist prompt carries (docs/ai-assist.md), as
 * escalated-laravel's Services\Ai\TicketContext.
 *
 * Subject, status, priority, department, requester name (email only when the
 * admin allows it), the public conversation oldest first, internal notes only
 * when the admin allows them, and for suggest-reply up to three matching
 * published knowledge-base articles. The oldest messages are dropped first to
 * stay under `escalated.ai.max_context_characters`.
 */
class TicketContext
{
    public const MAX_ARTICLES = 3;

    public const ARTICLE_CHARACTERS = 1500;

    public function __construct(
        private readonly AiSettings $settings,
        private readonly TicketPresenter $presenter,
        private readonly EntityManagerInterface $em,
        private readonly KnowledgeBaseSettings $knowledgeBase,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire(param: 'escalated.ai.max_context_characters')]
        private readonly int $maxContextCharacters = 24000,
    ) {
    }

    public function build(Ticket $ticket, bool $withKnowledgeBase = false): string
    {
        $limit = max(2000, $this->maxContextCharacters);

        $header = $this->header($ticket);
        $articles = $withKnowledgeBase ? $this->articles($ticket) : '';
        $budget = $limit - mb_strlen($header) - mb_strlen($articles);

        $messages = $this->messages($ticket);
        $dropped = 0;

        // Drop the oldest messages until the rest fit; the newest one always
        // stays, cut down if it alone is too long.
        while (\count($messages) > 1 && $this->length($messages) > $budget) {
            array_shift($messages);
            ++$dropped;
        }
        if ([] !== $messages && $this->length($messages) > $budget) {
            $messages[0] = self::limit($messages[0], max(500, $budget), ' [cut]');
        }

        $conversation = "Conversation, oldest first:\n";
        if ($dropped > 0) {
            $conversation .= "({$dropped} earlier message(s) left out for length.)\n";
        }
        $conversation .= [] === $messages ? "(no messages)\n" : implode("\n", $messages);

        return trim($header."\n".$conversation.('' !== $articles ? "\n".$articles : ''));
    }

    private function header(Ticket $ticket): string
    {
        $requester = $this->presenter->requester($ticket);
        $lines = [
            'Subject: '.self::plain($ticket->getSubject()),
            'Status: '.self::value($ticket->getStatus()),
            'Priority: '.self::value($ticket->getPriority()),
            'Department: '.($ticket->getDepartment()?->getName() ?? 'none'),
            'Customer: '.self::plain((string) ($requester['name'] ?? '')),
        ];
        $email = (string) ($requester['email'] ?? '');
        if ($this->settings->get('ai_include_customer_email') && '' !== $email) {
            $lines[] = 'Customer email: '.$email;
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @return list<string>
     */
    private function messages(Ticket $ticket): array
    {
        $entries = [];
        $requesterName = (string) ($this->presenter->requester($ticket)['name'] ?? '');

        if ('' !== trim((string) $ticket->getDescription())) {
            $entries[] = [$ticket->getCreatedAt(), 'Customer ('.self::plain($requesterName).')', (string) $ticket->getDescription()];
        }

        $notes = (bool) $this->settings->get('ai_include_internal_notes');
        $replies = array_values(array_filter(
            $ticket->getReplies()->toArray(),
            static fn (Reply $reply): bool => null === $reply->getDeletedAt() && ($notes || !$reply->isInternalNote()),
        ));
        usort($replies, static fn (Reply $a, Reply $b): int => [$a->getCreatedAt(), $a->getId()] <=> [$b->getCreatedAt(), $b->getId()]);

        foreach ($replies as $reply) {
            $entries[] = [$reply->getCreatedAt(), $this->author($ticket, $reply), $reply->getBody()];
        }

        $messages = [];
        foreach ($entries as [$at, $who, $body]) {
            $text = self::plain($body);
            if ('' === $text) {
                continue;
            }
            $messages[] = '['.$at->format('Y-m-d H:i')."] {$who}:\n{$text}\n";
        }

        return $messages;
    }

    private function author(Ticket $ticket, Reply $reply): string
    {
        $name = self::plain($this->presenter->replyAuthorName($ticket, $reply));

        if ($reply->isInternalNote()) {
            return 'Internal note by agent ('.$name.'), not visible to the customer';
        }

        return ($reply->isByAgent() ? 'Agent' : 'Customer').' ('.$name.')';
    }

    private function articles(Ticket $ticket): string
    {
        if (!$this->settings->get('ai_knowledge_base') || !$this->knowledgeBase->isEnabled()) {
            return '';
        }

        $words = [];
        foreach (preg_split('/[^\pL\pN]+/u', mb_strtolower($ticket->getSubject())) ?: [] as $word) {
            if (mb_strlen($word) >= 4) {
                $words[$word] = $word;
            }
        }
        $words = array_values($words);
        usort($words, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $words = \array_slice($words, 0, 5);

        if ([] === $words) {
            return '';
        }

        $qb = $this->em->createQueryBuilder()
            ->select('a')
            ->addSelect("CASE WHEN LOWER(a.title) LIKE :w0 ESCAPE '!' THEN 0 ELSE 1 END AS HIDDEN titleRank")
            ->from(Article::class, 'a')
            ->where('a.status = :published')
            ->setParameter('published', Article::STATUS_PUBLISHED);
        $any = [];
        foreach ($words as $i => $word) {
            $any[] = "LOWER(a.title) LIKE :w{$i} ESCAPE '!' OR LOWER(a.body) LIKE :w{$i} ESCAPE '!'";
            $qb->setParameter('w'.$i, KnowledgeBaseService::likePattern($word));
        }

        /** @var list<Article> $articles */
        $articles = $qb->andWhere(implode(' OR ', $any))
            ->orderBy('titleRank', 'ASC')
            ->addOrderBy('a.updatedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(self::MAX_ARTICLES)
            ->getQuery()
            ->getResult();

        if ([] === $articles) {
            return '';
        }

        $text = "Knowledge base articles that may help:\n";
        foreach ($articles as $article) {
            $text .= "\nTitle: ".self::plain($article->getTitle())."\n";
            $link = $this->articleUrl($article);
            if (null !== $link) {
                $text .= 'Link: '.$link."\n";
            }
            $text .= self::limit(self::plain((string) $article->getBody()), self::ARTICLE_CHARACTERS, ' [cut]')."\n";
        }

        return $text;
    }

    private function articleUrl(Article $article): ?string
    {
        try {
            return $this->urls->generate('escalated.customer.kb.show', ['slug' => $article->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (RoutingException) {
            return null;
        }
    }

    /**
     * @param list<string> $messages
     */
    private function length(array $messages): int
    {
        return array_sum(array_map('mb_strlen', $messages)) + \count($messages);
    }

    /** Laravel's Str::limit: the first $limit characters, then $end when anything was cut. */
    public static function limit(string $text, int $limit, string $end = '...'): string
    {
        return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, $limit)).$end;
    }

    /**
     * HTML to plain text: block ends become line breaks, tags go, entities
     * are decoded, runs of blank lines collapse.
     */
    public static function plain(string $html): string
    {
        $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $html) ?? $html;
        $text = preg_replace('/<\/\s*(p|div|li|h[1-6]|blockquote|tr)\s*>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/u", ' ', $text) ?? $text;
        $text = preg_replace("/ *\n */u", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/u", "\n\n", $text) ?? $text;

        return trim($text);
    }

    private static function value(string $value): string
    {
        return str_replace('_', ' ', '' === $value ? 'none' : $value);
    }
}
