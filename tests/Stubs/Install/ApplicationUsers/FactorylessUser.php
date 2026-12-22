<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install\ApplicationUsers;

use Laraplate\Core\Models\User;

/**
 * An application user rebased on Core's User that has no factory of its own.
 */
final class FactorylessUser extends User
{
    protected $table = 'users';
}
