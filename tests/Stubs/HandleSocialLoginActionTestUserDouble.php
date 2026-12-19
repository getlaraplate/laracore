<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Laraplate\Core\Models\User;

/**
 * Stub used to cover the path where userUpserter is null.
 * user_class() is set to this class; query() returns the mock builder that updateOrCreate().
 */
class HandleSocialLoginActionTestUserDouble extends User
{
    public static $queryBuilder;

    public static function query(): mixed
    {
        return self::$queryBuilder;
    }
}
