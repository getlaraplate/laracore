<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Coolsam\Modules\Resource;
use Filament\Panel;
use Laraplate\Core\Models\Role;
use Override;

/**
 * A resource whose parent asks for its module alone.
 */
final class UndeclaredRoleResource extends Resource
{
    #[Override]
    protected static ?string $model = Role::class;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'undeclared-roles';
    }

    public static function getPages(): array
    {
        return ['index' => UndeclaredRoleList::route('/')];
    }
}
