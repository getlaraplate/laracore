<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Tags\Tables;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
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
        self::configureTable(
            table: $table,
            columns: static function (Collection $columns): void {
                $columns->unshift(...[
                    TextColumn::make('name'),
                    TextColumn::make('slug')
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
        );

        self::searchTranslations($table);

        return $table->defaultSort(static fn (Builder $query): Builder => self::orderByShownSlug($query));
    }

    /**
     * Makes the name and the slug searchable in every language: they are columns of the translations, not of the tags.
     * Filament searches each one as a column of the relation, so the text is matched as in any other column, `%` and
     * `_` included. Called on the finished table: configureTable() marks every searchable column again, without its query.
     */
    private static function searchTranslations(Table $table): void
    {
        foreach (['name', 'slug'] as $attribute) {
            $translated_column = TextColumn::make('translations.' . $attribute)->table($table);

            $table->getColumn($attribute)?->searchable(
                query: static function (Builder $query, string $search) use ($translated_column): Builder {
                    $is_first = true;

                    return $translated_column->applySearchConstraint($query, $search, $is_first);
                },
                isIndividual: true,
            );
        }
    }

    /**
     * Orders by the slug the row shows: the content locale's, or the default locale's where that one is missing. Each
     * translation is joined once per locale: (tag_id, locale) is unique, so no row is duplicated, and soft-deleted
     * translations stay out of the join as they did out of the subquery. Tags with the same slug follow their id.
     *
     * The joins bring only columns of their own name, so a bare `id` or `created_at` elsewhere in the query is still
     * the one of the tag.
     *
     * @param  Builder<Tag>  $query
     * @return Builder<Tag>
     */
    private static function orderByShownSlug(Builder $query): Builder
    {
        $tag_table = new Tag()->getTable();
        $grammar = $query->getQuery()->getGrammar();

        $join_locale = static function (string $alias, string $locale) use ($query, $tag_table): void {
            $query->leftJoinSub(
                TagTranslation::query()
                    ->select(['tag_id as shown_tag_id', 'slug as shown_slug'])
                    ->where('locale', $locale),
                $alias,
                $alias . '.shown_tag_id',
                '=',
                $tag_table . '.id',
            );
        };

        if ($query->getQuery()->columns === null) {
            $query->select($tag_table . '.*');
        }

        $join_locale('tt_pref', LocaleContext::get());
        $join_locale('tt_def', LocaleContext::getDefault());

        return $query
            ->orderByRaw(sprintf('COALESCE(%s, %s)', $grammar->wrap('tt_pref.shown_slug'), $grammar->wrap('tt_def.shown_slug')))
            ->orderBy($tag_table . '.id');
    }
}
