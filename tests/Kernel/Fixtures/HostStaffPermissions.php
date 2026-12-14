<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Fixtures;

use Escalated\Symfony\Contract\StaffPermissionsInterface;

final class HostStaffPermissions implements StaffPermissionsInterface
{
    public function grants(int|string $userKey): array
    {
        return ((int) $userKey) > 0 ? ['ticket.view', 'ticket.edit'] : [];
    }
}
