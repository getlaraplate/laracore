<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Tags\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Resources\Tags\TagResource;
use Laraplate\Core\Filament\Utils\CreatesRecordFromFormState;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateTag extends CreateRecord
{
    use CreatesRecordFromFormState;
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = TagResource::class;
}
