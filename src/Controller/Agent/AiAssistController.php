<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Agent;

use Escalated\Symfony\Controller\UiController;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\Ai\AiAssist;
use Escalated\Symfony\Service\Ai\AiProviderException;
use Escalated\Symfony\Service\Ai\AiSettings;
use Escalated\Symfony\Service\TicketService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * AI assist for agents (docs/ai-assist.md), as escalated-laravel's
 * Agent\AiAssistController.
 *
 * Checks run in this order: agent access (403), the feature (404, so an
 * install that never turns AI assist on makes no outbound request), the
 * ticket's visibility (404) and view access (403), the per-agent rate limit
 * (429 with Retry-After), then the provider (422 with a readable message on
 * failure). Nothing is sent or saved on the ticket: the answer goes back to
 * the agent's browser only.
 */
class AiAssistController extends UiController
{
    public function __construct(
        private readonly AiSettings $settings,
        private readonly AiAssist $assist,
        private readonly TicketService $tickets,
        private readonly UserKeyResolver $userKeys,
        private readonly ?TicketAccess $access = null,
    ) {
    }

    #[Route('/agent/tickets/{reference}/ai/suggest-reply', name: 'escalated.agent.tickets.ai.suggest-reply', methods: ['POST'])]
    public function suggestReply(string $reference): JsonResponse
    {
        return $this->answer('suggest_reply', $reference, fn (Ticket $ticket, int|string|null $me): array => ['draft' => $this->assist->suggestReply($ticket, $me)]);
    }

    #[Route('/agent/tickets/{reference}/ai/summarize', name: 'escalated.agent.tickets.ai.summarize', methods: ['POST'])]
    public function summarize(string $reference): JsonResponse
    {
        return $this->answer('summarize', $reference, fn (Ticket $ticket, int|string|null $me): array => ['summary' => $this->assist->summarize($ticket, $me)]);
    }

    #[Route('/agent/ai/rewrite', name: 'escalated.agent.ai.rewrite', methods: ['POST'])]
    public function rewrite(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');
        if (!$this->settings->featureEnabled('rewrite')) {
            throw $this->createNotFoundException();
        }

        $payload = $this->payload($request);
        $errors = [];

        $text = $payload['text'] ?? null;
        if (!\is_string($text) || '' === trim($text)) {
            $errors['text'] = ['The text field is required.'];
        } elseif (mb_strlen($text) > AiAssist::MAX_REWRITE_CHARACTERS) {
            $errors['text'] = [sprintf('The text field must not be greater than %d characters.', AiAssist::MAX_REWRITE_CHARACTERS)];
        }

        $action = $payload['action'] ?? null;
        if (!\is_string($action) || '' === $action) {
            $errors['action'] = ['The action field is required.'];
        } elseif (!\in_array($action, AiAssist::REWRITE_ACTIONS, true)) {
            $errors['action'] = ['The selected action is invalid.'];
        }

        $language = $payload['language'] ?? null;
        if (null !== $language && !\is_string($language)) {
            $errors['language'] = ['The language field must be a string.'];
        } elseif ('translate' === $action && (null === $language || '' === trim($language))) {
            $errors['language'] = ['The language field is required when action is translate.'];
        } elseif (\is_string($language) && mb_strlen($language) > 60) {
            $errors['language'] = ['The language field must not be greater than 60 characters.'];
        }

        if ([] !== $errors) {
            return new JsonResponse(['message' => reset($errors)[0], 'errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        \assert(\is_string($text) && \is_string($action));

        return $this->answer('rewrite', null, fn (?Ticket $ticket, int|string|null $me): array => [
            'text' => $this->assist->rewrite($text, $action, \is_string($language) ? $language : null, $me),
        ]);
    }

    /**
     * @param callable(Ticket|null, int|string|null): array<string, string> $call
     */
    private function answer(string $feature, ?string $reference, callable $call): JsonResponse
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');
        if (!$this->settings->featureEnabled($feature)) {
            throw $this->createNotFoundException();
        }

        $ticket = null;
        if (null !== $reference) {
            $ticket = $this->tickets->find($reference);
            if (null === $ticket || null !== $ticket->getDeletedAt()) {
                throw $this->createNotFoundException('Ticket not found.');
            }
            // The lookup already applies visibility; this keeps the check
            // here too, so the endpoint never relies on that alone.
            $this->access?->assertVisible($ticket);
            $this->denyAccessUnlessGranted('ESCALATED_TICKET_VIEW', $ticket);
        }

        $user = $this->getUser();
        $me = $user instanceof UserInterface ? $this->userKeys->resolve($user) : null;

        if (!$this->assist->attempt($me)) {
            return new JsonResponse(
                ['message' => 'Too many AI requests. Try again in a minute.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $this->assist->retryAfter($me)],
            );
        }

        try {
            return new JsonResponse($call($ticket, $me));
        } catch (AiProviderException $e) {
            return new JsonResponse(['message' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}
