<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\CronJobs;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Resources\CronJobs\Pages\CreateCronJob;
use Laraplate\Core\Filament\Resources\CronJobs\Pages\EditCronJob;
use Laraplate\Core\Filament\Resources\CronJobs\Pages\ListCronJobs;
use Laraplate\Core\Filament\Resources\CronJobs\Schemas\CronJobForm;
use Laraplate\Core\Filament\Resources\CronJobs\Tables\CronJobsTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;
use Laraplate\Core\Models\CronJob;
use Override;
use UnitEnum;

final class CronJobResource extends Resource
{
    use HasTranslatedResourceLabels;
    use OpensDeletedRecords;

    #[Override]
    protected static ?string $model = CronJob::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCommandLine;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 5;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/cron-jobs';
    }

    public static function form(Schema $schema): Schema
    {
        return CronJobForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CronJobsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCronJobs::route('/'),
            'create' => CreateCronJob::route('/create'),
            'edit' => EditCronJob::route('/{record}/edit'),
        ];
    }
}
