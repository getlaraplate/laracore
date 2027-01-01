<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Pages\Page;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Models\Role;
use Override;

/**
 * A page for who may read the roles.
 */
final class DeclaredPage extends Page
{
    #[Override]
    protected static ?string $slug = 'declared-page';

    #[Override]
    protected static ?string $title = 'A declared page';

    #[Override]
    public static function canAccess(): bool
    {
        return PanelAbilities::may(ActionEnum::Select, Role::class);
    }
}
