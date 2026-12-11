<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail;

/**
 * One person a ticket notification email goes to. Every recipient gets their
 * own message, so the Reply-To can be bound to who received it.
 */
final class TicketMailRecipient
{
    /**
     * @param int|string|null $userId  the host user, or null for a guest known only by email
     * @param bool            $isAgent mailed as staff (assignee, follower) rather than as the requester
     */
    public function __construct(
        public readonly string $email,
        public readonly ?string $name,
        public readonly int|string|null $userId,
        public readonly bool $isAgent,
    ) {
    }
}
