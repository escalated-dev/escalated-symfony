<?php

declare(strict_types=1);

namespace Escalated\Symfony\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A user's attempts to enter a two-factor code in the current window. Only
 * Service\TwoFactorService::countAttempt() reads and writes it, in SQL. Not
 * part of the enrolment, whose row a transaction of the host may hold.
 */
#[ORM\Entity]
#[ORM\Table(name: 'escalated_two_factor_attempts')]
class TwoFactorAttempts
{
    /** The user's key as a string: as an integer, SQLite would number the rows itself. */
    #[ORM\Id]
    #[ORM\Column(name: 'user_key', type: Types::STRING, length: 255)]
    public string $userKey = '';

    #[ORM\Column(name: 'attempts', type: Types::INTEGER)]
    public int $attempts = 0;

    /** Unix time at which the window ends. */
    #[ORM\Column(name: 'reset_at', type: Types::BIGINT)]
    public int|string $resetAt = 0;
}
