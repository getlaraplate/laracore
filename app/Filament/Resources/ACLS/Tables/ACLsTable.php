<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\ACLS\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Casts\RelationFilter;
use Laraplate\Core\Casts\ScopeFilter;
use Laraplate\Core\Filament\Utils\HasTable;

final class ACLsTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(...[
                    TextColumn::make('permission.name')
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('description')
                        ->searchable()
                        ->toggleable(),
                    TextColumn::make('filters')
                        ->formatStateUsing(static fn (mixed $state): string => self::describeFilters($state))
                        ->wrap()
                        ->toggleable(),
                    TextColumn::make('sort')
                        ->toggleable(),
                ]);
            },
        );
    }

    /**
     * Render a {@see FiltersGroup} as a human readable expression, e.g.
     * `status = published and (country in ["IT","DE"])`.
     */
    public static function describeFilters(mixed $state): string
    {
        if (! $state instanceof FiltersGroup) {
            return '';
        }

        return self::describeGroup($state, isRoot: true);
    }

    private static function describeGroup(FiltersGroup $group, bool $isRoot = false): string
    {
        $parts = [];

        foreach ($group->filters as $node) {
            if ($node instanceof FiltersGroup) {
                $parts[] = self::describeGroup($node);
            } elseif ($node instanceof RelationFilter) {
                $parts[] = self::describeRelationFilter($node);
            } elseif ($node instanceof ScopeFilter) {
                $parts[] = self::describeScopeFilter($node);
            } else {
                $parts[] = self::describeFilter($node);
            }
        }

        if ($parts === []) {
            return '';
        }

        $expression = implode(sprintf(' %s ', $group->operator->value), $parts);

        return ($isRoot || count($parts) === 1) ? $expression : sprintf('(%s)', $expression);
    }

    private static function describeRelationFilter(RelationFilter $filter): string
    {
        return sprintf('%s has (%s)', $filter->relation, self::describeGroup($filter->filters, isRoot: true));
    }

    /**
     * Render a scope node as `scope name` or `scope name(arg, ...)`, e.g. `scope validAt(@today)`.
     */
    private static function describeScopeFilter(ScopeFilter $filter): string
    {
        if ($filter->parameters === []) {
            return 'scope ' . $filter->scope;
        }

        return sprintf('scope %s(%s)', $filter->scope, implode(', ', array_map(self::describeValue(...), $filter->parameters)));
    }

    private static function describeFilter(Filter $filter): string
    {
        return sprintf('%s %s %s', $filter->property, $filter->operator->value, self::describeValue($filter->value));
    }

    private static function describeValue(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
