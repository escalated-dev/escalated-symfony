<?php

declare(strict_types=1);

namespace Escalated\Symfony\Contract;

/** Optional host grants for staff ticket API and MCP requests when roles are off. */
interface StaffPermissionsInterface
{
    /** @return list<string> */
    public function grants(int|string $userKey): array;
}
