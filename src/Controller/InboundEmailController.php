<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller;

use Escalated\Symfony\Mail\Inbound\InboundEmailParser;
use Escalated\Symfony\Mail\Inbound\InboundEmailService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\TaggedIterator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Single ingress point for inbound-email webhooks.
 *
 * Dispatches the raw payload to the matching {@see InboundEmailParser}
 * (selected via the {@code ?adapter=...} query parameter or
 * {@code X-Escalated-Adapter} header), then resolves the parsed
 * message to a ticket via {@see InboundRouter}.
 *
 * Guarded by a constant-time shared-secret check on the
 * {@code X-Escalated-Inbound-Secret} header. The secret is passed
 * in via the bundle's container configuration — same value that
 * signs Reply-To addresses on outbound (symmetric).
 */
#[Route('/escalated/webhook/email', name: 'escalated.inbound_email.')]
final class InboundEmailController extends AbstractController
{
    /**
     * @param iterable<InboundEmailParser> $parsers
     */
    public function __construct(
        private readonly InboundEmailService $service,
        #[TaggedIterator('escalated.inbound_parser')]
        private readonly iterable $parsers,
        private readonly string $inboundSecret = '',
    ) {
    }

    #[Route('/inbound', name: 'inbound', methods: ['POST'])]
    public function inbound(Request $request): JsonResponse
    {
        if (!$this->verifySecret($request)) {
            return new JsonResponse(
                ['error' => 'missing or invalid inbound secret'],
                JsonResponse::HTTP_UNAUTHORIZED
            );
        }

        $adapter = (string) ($request->query->get('adapter') ?? $request->headers->get('X-Escalated-Adapter') ?? '');
        if ('' === $adapter) {
            return new JsonResponse(['error' => 'missing adapter'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $parser = $this->findParser($adapter);
        if (null === $parser) {
            return new JsonResponse(
                ['error' => "unknown adapter: {$adapter}"],
                JsonResponse::HTTP_BAD_REQUEST
            );
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['error' => 'invalid json body'], JsonResponse::HTTP_BAD_REQUEST);
        }

        try {
            $message = $parser->parse($payload);
        } catch (\Escalated\Symfony\Mail\Inbound\SesStorageException) {
            return new JsonResponse(['error' => 'stored message unavailable'], JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
        } catch (\Throwable) {
            return new JsonResponse(['error' => 'invalid payload'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $result = $this->service->process($message);

        $response = [
            'status' => match ($result->outcome) {
                InboundEmailService::OUTCOME_REPLIED_TO_EXISTING => 'matched',
                InboundEmailService::OUTCOME_CREATED_NEW => 'created',
                InboundEmailService::OUTCOME_SKIPPED => 'skipped',
                InboundEmailService::OUTCOME_REJECTED => 'rejected',
                default => 'unknown',
            },
            'outcome' => $result->outcome,
            'ticket_id' => $result->ticketId,
            'reply_id' => $result->replyId,
            'pending_attachment_downloads' => array_map(
                static fn ($p) => [
                    'name' => $p->name,
                    'content_type' => $p->contentType,
                    'size_bytes' => $p->sizeBytes,
                    'download_url' => $p->downloadUrl,
                ],
                $result->pendingAttachmentDownloads,
            ),
        ];
        // Why an agent's emailed reply was refused (agent replies by email).
        if (null !== $result->rejectionReason) {
            $response['reason'] = $result->rejectionReason;
        }

        return new JsonResponse($response, JsonResponse::HTTP_ACCEPTED);
    }

    private function findParser(string $adapter): ?InboundEmailParser
    {
        foreach ($this->parsers as $parser) {
            if ($parser->name() === $adapter) {
                return $parser;
            }
        }

        return null;
    }

    private function verifySecret(Request $request): bool
    {
        if ('' === $this->inboundSecret) {
            // Inbound signing not configured → disable the webhook
            // (prevents accidental unauthenticated routing).
            return false;
        }
        $provided = (string) ($request->headers->get('X-Escalated-Inbound-Secret') ?? '');
        if ('' === $provided) {
            return false;
        }

        return hash_equals($this->inboundSecret, $provided);
    }
}
