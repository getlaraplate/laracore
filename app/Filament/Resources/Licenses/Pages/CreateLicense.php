<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Licenses\Pages;

use Filament\Resources\Pages\CreateRecord;
use Laraplate\Core\Filament\Resources\Licenses\LicenseResource;
use Laraplate\Core\Filament\Utils\HasCloseOrCancelFormAction;
use Override;

final class CreateLicense extends CreateRecord
{
    use HasCloseOrCancelFormAction;

    #[Override]
    protected static string $resource = LicenseResource::class;
}
