<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Fields\Pages;

use Filament\Resources\Pages\EditRecord;
use Laraplate\Core\Filament\Resources\Fields\FieldResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Laraplate\Core\Filament\Utils\ReportsApprovalOutcome;
use Override;

final class EditField extends EditRecord
{
    use HasCloseOrCancelFormAction;
    use ReportsApprovalOutcome;

    #[Override]
    protected static string $resource = FieldResource::class;

    protected function getHeaderActions(): array
    {
        return [
            self::approvalAwareDeleteAction(),
            self::approvalAwareForceDeleteAction(),
            self::approvalAwareRestoreAction(),
        ];
    }
}
