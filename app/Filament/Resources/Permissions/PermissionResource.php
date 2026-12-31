<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Permissions;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Resources\Permissions\Pages\CreatePermission;
use Laraplate\Core\Filament\Resources\Permissions\Pages\EditPermission;
use Laraplate\Core\Filament\Resources\Permissions\Pages\ListPermissions;
use Laraplate\Core\Filament\Resources\Permissions\Schemas\PermissionForm;
use Laraplate\Core\Filament\Resources\Permissions\Tables\PermissionsTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Models\Permission;
use Override;
use UnitEnum;

final class PermissionResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Permission::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 3;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/permissions';
    }

    public static function form(Schema $schema): Schema
    {
        return PermissionForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PermissionsTable::configure($table);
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
            'index' => ListPermissions::route('/'),
            'create' => CreatePermission::route('/create'),
            'edit' => EditPermission::route('/{record}/edit'),
        ];
    }
}
