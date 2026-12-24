<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Modules\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Resources\Modules\ModuleResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Override;

final class ListModules extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = ModuleResource::class;
}
