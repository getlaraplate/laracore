<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Tags\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Laraplate\Core\Filament\Utils\HasTable;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\Translations\TagTranslation;
use Laraplate\Core\Services\TagTypeRegistry;

final class TagsTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $columns): void {
                $columns->unshift(...[
                    TextColumn::make('name')
                        ->searchable(),
                    TextColumn::make('slug')
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: true),
                    TextColumn::make('type')
                        ->default(static fn (): string => __('app.fields.no_type'))
                        ->icon(static fn (Tag $record): ?string => resolve(TagTypeRegistry::class)->heroiconFor($record->type))
                        ->formatStateUsing(static function (Tag $record, string $state): string {
                            $letter = resolve(TagTypeRegistry::class)->letterFor($record->type);

                            return $letter === null ? $state : $letter . ' ' . $state;
                        })
                        ->searchable()
                        ->toggleable(isToggledHiddenByDefault: false),
                ]);
            },
        )
            ->defaultSort(static fn (Builder $query): Builder => self::orderByShownSlug($query));
    }

    /**
     * Orders by the slug the row shows: the content locale's, or the default locale's where that one is missing. Each
     * translation is joined once per locale: (tag_id, locale) is unique, so no row is duplicated, and soft-deleted
     * translations stay out of the join as they did out of the subquery. Tags with the same slug follow their id.
     *
     * @param  Builder<Tag>  $query
     * @return Builder<Tag>
     */
    private static function orderByShownSlug(Builder $query): Builder
    {
        $tag_table = new Tag()->getTable();
        $translations_table = new TagTranslation()->getTable();
        $grammar = $query->getQuery()->getGrammar();
        $is_deleted_column = new TagTranslation()->getIsDeletedColumn();

        $join_locale = static function (string $alias, string $locale) use ($query, $translations_table, $tag_table, $is_deleted_column): void {
            $query->leftJoin(
                sprintf('%s as %s', $translations_table, $alias),
                static function (JoinClause $join) use ($alias, $locale, $tag_table, $is_deleted_column): void {
                    $join->on($alias . '.tag_id', '=', $tag_table . '.id')
                        ->where($alias . '.locale', '=', $locale)
                        ->where($alias . '.' . $is_deleted_column, '=', false);
                },
            );
        };

        if ($query->getQuery()->columns === null) {
            $query->select($tag_table . '.*');
        }

        $join_locale('tt_pref', LocaleContext::get());
        $join_locale('tt_def', LocaleContext::getDefault());

        return $query
            ->orderByRaw(sprintf('COALESCE(%s, %s)', $grammar->wrap('tt_pref.slug'), $grammar->wrap('tt_def.slug')))
            ->orderBy($tag_table . '.id');
    }
}
