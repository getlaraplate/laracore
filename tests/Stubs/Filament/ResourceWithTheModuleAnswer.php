<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Coolsam\Modules\Traits\CanAccessTrait;
use Filament\Resources\Resource;
use Laraplate\Core\Models\Role;
use Override;

/**
 * A resource of Filament that answers with the trait of the modules, which asks for the module alone.
 */
final class ResourceWithTheModuleAnswer extends Resource
{
    use CanAccessTrait;

    #[Override]
    protected static ?string $model = Role::class;
}
