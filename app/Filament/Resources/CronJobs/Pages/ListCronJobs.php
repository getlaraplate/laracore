<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\CronJobs\Pages;

use Filament\Resources\Pages\ListRecords;
use Laraplate\Core\Filament\Resources\CronJobs\CronJobResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Override;

final class ListCronJobs extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = CronJobResource::class;
}
