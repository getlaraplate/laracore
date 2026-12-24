<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Settings\Pages;

use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Grouping\Group;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Laraplate\Core\Filament\Resources\Settings\SettingResource;
use Laraplate\Core\Filament\Utils\HasRecords;
use Laraplate\Core\Models\Setting;
use Override;

final class ListSettings extends ListRecords
{
    use HasRecords;

    #[Override]
    protected static string $resource = SettingResource::class;

    public function getTabs(): array
    {
        $counts_by_group = SettingResource::getEloquentQuery()
            ->select('group_name')->pluck('group_name')->countBy()->toArray();

        if (count($counts_by_group) < 2) {
            return [];
        }

        $counts = array_merge(['all' => (int) array_sum($counts_by_group)], $counts_by_group);

        $tabs = [
            'all' => Tab::make(__('app.sections.all'))->badge($counts['all']),
        ];

        ksort($counts_by_group);

        foreach ($counts_by_group as $group => $count) {
            if ($count === 0) {
                continue;
            }

            $label = Str::studly((string) $group);

            $tabs[$group] = Tab::make($label)
                ->badge($count)
                ->modifyQueryUsing(fn (Builder $query) => $query->where('group_name', $group));
        }

        $this->groups[] = Group::make('group_name')
            ->label(__('app.fields.group_name'))
            ->getTitleFromRecordUsing(fn (Setting $record): string => Str::studly($record->group_name));

        return $tabs;
    }
}
