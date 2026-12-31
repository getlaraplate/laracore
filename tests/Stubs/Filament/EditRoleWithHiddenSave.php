<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

/**
 * An edit page that hides its save button for a reason of its own.
 */
final class EditRoleWithHiddenSave extends EditRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = RoleResource::class;

    #[Override]
    protected function getSaveFormAction(): Action
    {
        return parent::getSaveFormAction()->hidden(true);
    }
}
