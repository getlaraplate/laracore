<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Roles;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Resources\Roles\Pages\CreateRole;
use Laraplate\Core\Filament\Resources\Roles\Pages\EditRole;
use Laraplate\Core\Filament\Resources\Roles\Pages\ListRoles;
use Laraplate\Core\Filament\Resources\Roles\Schemas\RoleForm;
use Laraplate\Core\Filament\Resources\Roles\Tables\RolesTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;
use Laraplate\Core\Models\Role;
use Override;
use UnitEnum;

final class RoleResource extends Resource
{
    use HasTranslatedResourceLabels;
    use OpensDeletedRecords;

    #[Override]
    protected static ?string $model = Role::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 2;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/roles';
    }

    public static function form(Schema $schema): Schema
    {
        return RoleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RolesTable::configure($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('permissions'))
            ->defaultSort('name');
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
            'index' => ListRoles::route('/'),
            'create' => CreateRole::route('/create'),
            'edit' => EditRole::route('/{record}/edit'),
        ];
    }
}
