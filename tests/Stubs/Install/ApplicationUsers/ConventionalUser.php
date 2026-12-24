<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install\ApplicationUsers;

use Laraplate\Core\Models\User;

/**
 * An application user rebased on Core's User whose factory is found by Laravel's factory naming.
 */
final class ConventionalUser extends User
{
    protected $table = 'users';
}
