<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Stubs\Auth;

use Modules\Core\Models\User;
use Override;

/**
 * Counts how many times the permission check ran, to prove a list is decided once and not per row.
 */
class CountingUserStub extends User
{
    public static int $permissionChecks = 0;

    #[Override]
    public function hasPermission(string $permission, ?string $guard_name = null): bool
    {
        self::$permissionChecks++;

        return parent::hasPermission($permission, $guard_name);
    }
}
