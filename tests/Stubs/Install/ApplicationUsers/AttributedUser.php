<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install\ApplicationUsers;

use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Laraplate\Core\Models\User;

/**
 * An application user rebased on Core's User that names its own factory with `#[UseFactory]`.
 */
#[UseFactory(OwnUserFactory::class)]
final class AttributedUser extends User
{
    protected $table = 'users';
}
