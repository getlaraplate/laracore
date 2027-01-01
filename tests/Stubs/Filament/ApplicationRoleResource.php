<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Models\Role;
use Override;

/**
 * A resource outside the modules: no module has the name its namespace gives.
 */
final class ApplicationRoleResource extends Resource
{
    #[Override]
    protected static ?string $model = Role::class;

    #[Override]
    public static function getCurrentModuleName(): string
    {
        return 'filament';
    }
}
