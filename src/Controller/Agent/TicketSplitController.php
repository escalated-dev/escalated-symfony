<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Agent;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Reply;
use Escalated\Symfony\Security\UserKeyResolver;
use Escalated\Symfony\Service\TicketService;
use Escalated\Symfony\Service\TicketSplittingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/agent/tickets', name: 'escalated.agent.tickets.')]
class TicketSplitController extends AbstractController
{
    public function __construct(
        private readonly TicketService $ticketService,
        private readonly TicketSplittingService $splittingService,
        private readonly EntityManagerInterface $em,
        private readonly UserKeyResolver $userKeys,
    ) {
    }

    #[Route('/{reference}/split', name: 'split', methods: ['POST'])]
    public function split(string $reference, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_AGENT');

        $ticket = $this->ticketService->find($reference);
        if (null === $ticket) {
            throw $this->createNotFoundException('Ticket not found.');
        }

        $replyId = $request->getPayload()->get('reply_id');
        $replyId = \is_int($replyId) || \is_string($replyId)
            ? filter_var($replyId, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]])
            : false;
        if (false === $replyId) {
            return new JsonResponse(['error' => 'The reply_id must be the id of a reply.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $reply = $this->em->getRepository(Reply::class)->findOneBy(['id' => $replyId]);
        if (null === $reply) {
            throw $this->createNotFoundException('Reply not found.');
        }

        $subject = $request->getPayload()->getString('subject');
        $overrides = [];
        if ('' !== $subject) {
            $overrides['subject'] = $subject;
        }

        try {
            $newTicket = $this->splittingService->splitTicket(
                $ticket,
                $reply,
                $this->userKeys->require($this->getUser()),
                $overrides,
            );
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->addFlash('success', sprintf('Ticket split. New ticket: %s', $newTicket->getReference()));

        return $this->redirectToRoute('escalated.agent.tickets.show', [
            'reference' => $newTicket->getReference(),
        ]);
    }
}
