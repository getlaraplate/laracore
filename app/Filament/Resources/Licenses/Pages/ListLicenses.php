<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Licenses\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Resources\Licenses\LicenseResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Override;

final class ListLicenses extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = LicenseResource::class;
}
