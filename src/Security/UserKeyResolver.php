<?php

declare(strict_types=1);

namespace Escalated\Symfony\Security;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Doctrine\UserIdType;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;

/**
 * Resolves the host user's primary key for the current security user -- the
 * value Escalated stores in requester_id, assigned_to, agent_profiles.user_id
 * and so on.
 *
 * getUserIdentifier() is not that value: for a session user it is whatever
 * the provider loads by (typically the email). For an API token user it is the
 * token owner's id, which is the key.
 */
class UserKeyResolver
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ?\Doctrine\Persistence\ManagerRegistry $registry = null,
    ) {
    }

    public function resolve(UserInterface $user): int|string|null
    {
        if ($user instanceof ApiTokenUser) {
            return self::normalize($user->getUserIdentifier());
        }

        $manager = $this->registry?->getManagerForClass($user::class) ?? $this->em;
        $factory = $manager->getMetadataFactory();
        if (!$factory->hasMetadataFor($user::class) && $factory->isTransient($user::class)) {
            return null;
        }

        $idValues = $manager->getClassMetadata($user::class)->getIdentifierValues($user);
        $id = reset($idValues);

        if (false === $id || null === $id) {
            return null;
        }

        return self::normalize($id);
    }

    /**
     * The key of the user acting on a staff action, who must have one: the
     * action records it (reply author, snoozed by, the agent's own state).
     *
     * @throws HostUserNotConfiguredException when the user is not a Doctrine entity, or was never persisted
     */
    public function require(UserInterface $user): int|string
    {
        $key = $this->resolve($user);
        if (null !== $key) {
            return $key;
        }

        if ($user instanceof ApiTokenUser) {
            throw HostUserNotConfiguredException::noKey($user::class);
        }

        $manager = $this->registry?->getManagerForClass($user::class) ?? $this->em;
        $factory = $manager->getMetadataFactory();
        if (!$factory->hasMetadataFor($user::class) && $factory->isTransient($user::class)) {
            throw HostUserNotConfiguredException::notAnEntity($user::class);
        }

        throw HostUserNotConfiguredException::noKey($user::class);
    }

    /**
     * Shape a stored or submitted user id the way the host's key type does:
     * numeric ids become ints for int/bigint keys, uuid/string keys stay strings.
     */
    public static function normalize(mixed $id): int|string|null
    {
        if (is_int($id)) {
            return $id;
        }

        if (is_string($id)) {
            if ('' === $id) {
                return null;
            }

            $type = strtolower((string) ($_ENV['ESCALATED_USER_KEY_TYPE'] ?? getenv('ESCALATED_USER_KEY_TYPE') ?: 'int'));

            return !in_array($type, ['uuid', 'string', 'varchar'], true) && is_numeric($id) ? (int) $id : $id;
        }

        return is_numeric($id) ? (int) $id : (string) $id;
    }

    /**
     * Whether a submitted or stored value is a user key as the host writes it.
     */
    public static function isKey(mixed $value): bool
    {
        if ((!\is_int($value) && !\is_string($value)) || '' === $value) {
            return false;
        }
        $key = self::normalize($value);

        return null !== $key && self::isPossible($key) && (string) $key === (string) $value;
    }

    /**
     * Whether a normalized key can be one of the host's: PostgreSQL refuses to
     * compare an integer column with anything else, and Doctrine's UUID and
     * ULID types throw on a value that is neither.
     */
    public static function isPossible(int|string $key): bool
    {
        return match (UserIdType::keyType()) {
            'int' => \is_int($key) && $key >= -2147483648 && $key <= 2147483647,
            'bigint' => \is_int($key),
            'uuid' => \is_string($key) && (Uuid::isValid($key) || Ulid::isValid($key)),
            default => true,
        };
    }
}
