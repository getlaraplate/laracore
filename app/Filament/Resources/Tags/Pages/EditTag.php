<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Tags\Pages;

use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Resources\Tags\TagResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\Core\Filament\Utils\UpdatesRecordFromFormState;
use Override;

final class EditTag extends EditRecord
{
    use HasCloseOrCancelFormAction;
    use UpdatesRecordFromFormState;

    #[Override]
    protected static string $resource = TagResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
