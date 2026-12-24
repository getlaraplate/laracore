<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\ACLS\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Resources\ACLS\ACLResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Override;

final class ListACLs extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = ACLResource::class;
}
