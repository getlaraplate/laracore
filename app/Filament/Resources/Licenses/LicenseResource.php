<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Licenses;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Resources\Licenses\Pages\CreateLicense;
use Laraplate\Core\Filament\Resources\Licenses\Pages\EditLicense;
use Laraplate\Core\Filament\Resources\Licenses\Pages\ListLicenses;
use Laraplate\Core\Filament\Resources\Licenses\Schemas\LicenseForm;
use Laraplate\Core\Filament\Resources\Licenses\Tables\LicensesTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Models\License;
use Override;
use UnitEnum;

final class LicenseResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = License::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFingerPrint;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 6;

    /**
     * Licenses only exist as a feature when the `auth.licenses.enabled` setting turns it on.
     */
    #[Override]
    public static function canAccess(): bool
    {
        return (bool) config('core.auth.licenses.enabled') && parent::canAccess();
    }

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/licenses';
    }

    public static function form(Schema $schema): Schema
    {
        return LicenseForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return LicensesTable::configure($table);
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
            'index' => ListLicenses::route('/'),
            'create' => CreateLicense::route('/create'),
            'edit' => EditLicense::route('/{record}/edit'),
        ];
    }
}
