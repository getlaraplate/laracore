<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\ACLS\Pages;

use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Resources\ACLS\ACLResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class EditACL extends EditRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = ACLResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
