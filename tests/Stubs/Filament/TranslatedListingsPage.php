<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable as HasTableContract;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;
use Livewire\Component;

/**
 * A page with the default table of a translated model.
 */
final class TranslatedListingsPage extends Component implements HasActions, HasSchemas, HasTableContract
{
    use HasTable;
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    public function table(Table $table): Table
    {
        return self::configureTable(
            table: $table->query(static fn (): Builder => TranslatedListing::query()),
            columns: static function (Collection $columns): void {
                $columns->push(TextColumn::make('code')->searchable()->sortable());
            },
        );
    }

    public function render(): string
    {
        return '<div>{{ $this->table }}</div>';
    }
}
