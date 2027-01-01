<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\ACLS;

use BackedEnum;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Laraplate\Core\Filament\Resource;
use Laraplate\Core\Filament\Resources\ACLS\Pages\CreateACL;
use Laraplate\Core\Filament\Resources\ACLS\Pages\EditACL;
use Laraplate\Core\Filament\Resources\ACLS\Pages\ListACLs;
use Laraplate\Core\Filament\Resources\ACLS\Schemas\ACLForm;
use Laraplate\Core\Filament\Resources\ACLS\Tables\ACLsTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Filament\Utils\OpensDeletedRecords;
use Laraplate\Core\Models\ACL;
use Override;
use UnitEnum;

final class ACLResource extends Resource
{
    use HasTranslatedResourceLabels;
    use OpensDeletedRecords;

    #[Override]
    protected static ?string $model = ACL::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLockClosed;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 4;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/acls';
    }

    public static function form(Schema $schema): Schema
    {
        return ACLForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ACLsTable::configure($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('permission'))
            ->defaultSort('priority', 'desc');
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
            'index' => ListACLs::route('/'),
            'create' => CreateACL::route('/create'),
            'edit' => EditACL::route('/{record}/edit'),
        ];
    }
}
