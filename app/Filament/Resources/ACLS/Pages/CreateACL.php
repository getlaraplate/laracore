<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\ACLS\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Resources\ACLS\ACLResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateACL extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ACLResource::class;
}
