<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Roles\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateRole extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = RoleResource::class;
}
