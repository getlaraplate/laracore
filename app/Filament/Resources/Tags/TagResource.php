<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Tags;

use BackedEnum;
use Coolsam\Modules\Resource;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Laraplate\Core\Filament\Resources\Tags\Pages\CreateTag;
use Laraplate\Core\Filament\Resources\Tags\Pages\EditTag;
use Laraplate\Core\Filament\Resources\Tags\Pages\ListTags;
use Laraplate\Core\Filament\Resources\Tags\Schemas\TagForm;
use Laraplate\Core\Filament\Resources\Tags\Tables\TagsTable;
use Laraplate\Core\Filament\Utils\HasTranslatedResourceLabels;
use Laraplate\Core\Models\Tag;
use Override;
use UnitEnum;

final class TagResource extends Resource
{
    use HasTranslatedResourceLabels;

    #[Override]
    protected static ?string $model = Tag::class;

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?int $navigationSort = 90;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'core/tags';
    }

    public static function form(Schema $schema): Schema
    {
        return TagForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TagsTable::configure($table);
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
            'index' => ListTags::route('/'),
            'create' => CreateTag::route('/create'),
            'edit' => EditTag::route('/{record}/edit'),
        ];
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()
            ->withoutGlobalScopes([
                SoftDeletingScope::class,
            ]);
    }
}
