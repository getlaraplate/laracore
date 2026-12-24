<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Cache;

use Laraplate\Core\Models\User;

/**
 * A user declaring the group relations {@see \Laraplate\Core\Cache\Labels\CacheScope} reads when they are loaded. The
 * tests set their records with setRelation(); the methods only have to exist.
 */
final class GroupedCacheScopeUser extends User
{
    public function groups(): null
    {
        return null;
    }

    public function user_groups(): null
    {
        return null;
    }

    public function user_roles(): null
    {
        return null;
    }
}
