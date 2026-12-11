<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mail;

use Doctrine\Persistence\ManagerRegistry;
use Escalated\Symfony\Entity\Ticket;
use Escalated\Symfony\Rendering\UserDirectory;

/**
 * Finds the addresses ticket notification email goes to. The bundle stores
 * only user keys, so host users are looked up in the host's user entity
 * (`escalated.user_class`, or a requester's own class): their `getEmail()`,
 * and `getName()` when there is one. A user without a valid address is
 * skipped.
 */
class TicketMailRecipients
{
    public function __construct(
        private readonly UserDirectory $users,
        private readonly ?ManagerRegistry $doctrine = null,
    ) {
    }

    /**
     * Host users as staff recipients, in the order given, without repeats.
     *
     * @param iterable<int|string|null> $ids
     *
     * @return list<TicketMailRecipient>
     */
    public function agents(iterable $ids): array
    {
        $wanted = [];
        foreach ($ids as $id) {
            if (self::isUser($id)) {
                $wanted[(string) $id] = $id;
            }
        }
        if ([] === $wanted) {
            return [];
        }

        $found = $this->users->findMany(array_values($wanted));
        $recipients = [];
        foreach ($wanted as $key => $id) {
            $user = $found[$key] ?? null;
            $email = self::address($user['email'] ?? null);
            if (null !== $email) {
                $recipients[] = new TicketMailRecipient($email, self::name($user['name'] ?? null, $email), $user['id'] ?? $id, true);
            }
        }

        return $recipients;
    }

    /**
     * The ticket's requester, as escalated-laravel's guestNotificationEmail():
     * the guest email when the ticket has one (unless it is the requester
     * user's own address), else the requester user, else the ticket's
     * contact.
     */
    public function requester(Ticket $ticket): ?TicketMailRecipient
    {
        $user = $this->requesterUser($ticket);
        $guestEmail = self::address($ticket->getGuestEmail());
        if (null !== $guestEmail && (null === $user || 0 !== strcasecmp($user->email, $guestEmail))) {
            return new TicketMailRecipient($guestEmail, self::name($ticket->getGuestName(), $guestEmail), null, false);
        }
        if (null !== $user) {
            return $user;
        }

        $contact = $ticket->getContact();
        $contactEmail = self::address($contact?->getEmail());
        if (null !== $contactEmail) {
            return new TicketMailRecipient($contactEmail, self::name($contact?->getName(), $contactEmail), null, false);
        }

        return null;
    }

    /**
     * A host user id that names a person: not empty and not the guest
     * placeholder 0.
     */
    public static function isUser(int|string|null $id): bool
    {
        return null !== $id && '' !== (string) $id && '0' !== (string) $id;
    }

    public static function sameUser(int|string|null $a, int|string|null $b): bool
    {
        return self::isUser($a) && self::isUser($b) && (string) $a === (string) $b;
    }

    private function requesterUser(Ticket $ticket): ?TicketMailRecipient
    {
        $id = $ticket->getRequesterId();
        if (!self::isUser($id)) {
            return null;
        }

        $class = $ticket->getRequesterClass();
        if (null !== $class && null !== $this->doctrine && class_exists($class)) {
            try {
                $user = $this->doctrine->getManagerForClass($class)?->find($class, $id);
            } catch (\Throwable) {
                $user = null;
            }
            if (\is_object($user) && method_exists($user, 'getEmail')) {
                $email = self::address($user->getEmail());
                if (null === $email) {
                    return null;
                }
                $name = method_exists($user, 'getName') ? $user->getName() : null;

                return new TicketMailRecipient($email, self::name(\is_string($name) ? $name : null, $email), $id, false);
            }
        }

        $found = $this->users->find($id);
        $email = self::address($found['email'] ?? null);

        return null !== $email ? new TicketMailRecipient($email, self::name($found['name'] ?? null, $email), $id, false) : null;
    }

    private static function address(mixed $value): ?string
    {
        if (!\is_string($value)) {
            return null;
        }
        $value = trim($value);

        return false !== filter_var($value, \FILTER_VALIDATE_EMAIL) ? $value : null;
    }

    /** A display name; null when it is only the address again. */
    private static function name(?string $name, string $email): ?string
    {
        $name = null !== $name ? trim($name) : '';

        return '' === $name || 0 === strcasecmp($name, $email) ? null : $name;
    }
}
