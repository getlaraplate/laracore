<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install\ApplicationUsers;

use Laraplate\Core\Models\User;

/**
 * An application user rebased on Core's User that names its own factory with the `$factory` property.
 */
final class PropertyFactoryUser extends User
{
    /**
     * @var class-string<PropertyUserFactory>
     */
    protected static $factory = PropertyUserFactory::class;

    protected $table = 'users';
}
