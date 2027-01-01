<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Resources\Pages\ListRecords;
use Override;

final class UndeclaredRoleList extends ListRecords
{
    #[Override]
    protected static string $resource = UndeclaredRoleResource::class;
}
