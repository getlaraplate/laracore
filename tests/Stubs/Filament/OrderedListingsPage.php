<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable as HasTableContract;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;
use Override;

/**
 * A page of the panel with the default table of a sortable model.
 */
final class OrderedListingsPage extends Page implements HasTableContract
{
    use HasTable;
    use InteractsWithTable;

    #[Override]
    protected static ?string $slug = 'ordered-listings';

    #[Override]
    public static function canAccess(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return self::configureTable(
            table: $table->query(static fn (): Builder => OrderedListing::query()),
            columns: static function (Collection $columns): void {
                $columns->push(TextColumn::make('code'));
            },
        );
    }

    #[Override]
    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }
}
