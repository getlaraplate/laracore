<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Users\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Override;

final class ListUsers extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = UserResource::class;
}
