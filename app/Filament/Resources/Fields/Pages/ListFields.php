<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Fields\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Resources\Fields\FieldResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Override;

final class ListFields extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = FieldResource::class;
}
