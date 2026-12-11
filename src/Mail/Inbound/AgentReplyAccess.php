<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail\Inbound;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\AgentProfile;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Security\EnsureAdminVoter;
use Escalated\Symfony\Security\TicketAccess;
use Escalated\Symfony\Security\UserKeyResolver;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Who may answer a ticket by email, decided with no one signed in.
 *
 * Staff is who the ESCALATED_AGENT and ESCALATED_ADMIN voters let in: a user
 * with an agent profile, or with ROLE_ESCALATED_ADMIN. Whether they may reply
 * to a ticket is the visibility the agent pages apply
 * ({@see TicketAccess}: `ticket_access.visibility: department` and account
 * scoping). Without the access service nobody qualifies, so the check fails
 * closed.
 */
class AgentReplyAccess
{
    public function __construct(
        private readonly ?TicketAccess $access = null,
        private readonly ?EntityManagerInterface $em = null,
        private readonly ?UserKeyResolver $keys = null,
    ) {
    }

    /**
     * The user's key as the rest of the bundle stores it (an integer for an
     * integer primary key), falling back to the key from the address.
     */
    public function key(UserInterface $user, int|string $id): int|string
    {
        return $this->keys?->resolve($user) ?? $id;
    }

    /** The host user with this key, or null. */
    public function user(int|string $id): ?UserInterface
    {
        return $this->access?->findUser($id);
    }

    /** The email address stored on the user's account, or null. */
    public function storedEmail(UserInterface $user): ?string
    {
        if (!method_exists($user, 'getEmail')) {
            return null;
        }
        $email = $user->getEmail();

        return \is_string($email) && '' !== trim($email) ? trim($email) : null;
    }

    /** An agent (agent profile) or an Escalated admin. */
    public function isStaff(UserInterface $user, int|string $id): bool
    {
        if (EnsureAdminVoter::hasAdminRole($user)) {
            return true;
        }

        return null !== $this->em?->getRepository(AgentProfile::class)->findOneBy(['userId' => $id]);
    }

    /** Whether the user with this key is staff; false when there is no such user. */
    public function isStaffId(int|string $id): bool
    {
        $user = $this->user($id);

        return null !== $user && $this->isStaff($user, $id);
    }

    /** Staff who can see, and so reply to, the ticket. */
    public function canReply(UserInterface $user, int|string $id, Ticket $ticket): bool
    {
        if (null === $this->access || !$this->isStaff($user, $id)) {
            return false;
        }

        return (bool) $this->access->runAs($user, fn (): bool => $this->access->visibleEntity($ticket));
    }
}
