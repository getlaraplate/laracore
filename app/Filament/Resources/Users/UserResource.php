<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Users;

use App\Models\User;
use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Resources\Users\Pages\CreateUser;
use Laraplate\Core\Filament\Resources\Users\Pages\EditUser;
use Laraplate\Core\Filament\Resources\Users\Pages\ListUsers;
use Laraplate\Core\Filament\Resources\Users\RelationManagers\ApiTokensRelationManager;
use Laraplate\Core\Filament\Resources\Users\Schemas\UserForm;
use Laraplate\Core\Filament\Resources\Users\Tables\UsersTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;
use Override;
use UnitEnum;

final class UserResource extends Resource
{
    use HasTranslatedResourceLabels;
    use OpensDeletedRecords;

    #[Override]
    protected static ?string $model = User::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 1;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/users';
    }

    public static function form(Schema $schema): Schema
    {
        return UserForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return UsersTable::configure($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('roles')->afterQuery(static fn (Collection $users) => resolve(PrivilegeGuard::class)->prepareFor($users)))
            ->defaultSort('name');
    }

    public static function getRelations(): array
    {
        return [
            ApiTokensRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
