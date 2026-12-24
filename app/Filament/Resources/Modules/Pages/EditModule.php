<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Modules\Pages;

use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Resources\Modules\ModuleResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class EditModule extends EditRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ModuleResource::class;
}
