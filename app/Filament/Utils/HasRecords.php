<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Filament\Actions\CreateAction;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\View;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Override;
use ReflectionClass;

trait HasRecords
{
    use ReportsLockRefusal;
    use ShowsModelValidation;

    /**
     * @var list<\Filament\Tables\Grouping\Group|string>
     */
    private array $groups = [];

    /**
     * Measure fetch time and share it for the pagination overview (e.g. "Mostrati da 1 a 10 di 15,021 risultati in 0.12 s").
     *
     * @return Collection<int, Model>|Paginator<int, Model>|CursorPaginator<int, Model>
     */
    public function getTableRecords(): Collection|Paginator|CursorPaginator
    {
        $start = microtime(true);
        $records = parent::getTableRecords();
        $ms = (int) round((microtime(true) - $start) * 1000);
        $seconds = $ms >= 1000 ? round($ms / 1000, 2) : round($ms / 1000, 3);
        View::share('tableFetchDurationSeconds', $seconds);

        return $records;
    }

    protected function getHeaderActions(): array
    {
        $model = self::getResource()::getModel();
        $model_instance = new ReflectionClass($model)->newInstanceWithoutConstructor();

        // newInstanceWithoutConstructor() gives back a bare object.
        $can_create = $model_instance instanceof Model && PanelAbilities::may(ActionEnum::Insert, $model_instance);

        return $can_create ? [
            CreateAction::make()->icon(Heroicon::OutlinedPlus),
        ] : [];
    }

    #[Override]
    protected function makeTable(): Table
    {
        $table = parent::makeTable();

        if (count($this->groups) > 0) {
            $table->groups($this->groups);
        }

        return $table;
    }
}
