<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Roles\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Override;

final class ListRoles extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = RoleResource::class;
}
