<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Media\Tables;

use Closure;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;
use Laraplate\Core\Cache\Labels\CacheLabel;
use Laraplate\Core\Cache\Labels\LabelledCache;
use Laraplate\Core\Filament\Resources\Media\MediaResource;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Filament\Utils\HasTable;
use Laraplate\Core\Models\Media;

/**
 * The gallery listing (M22): a filterable, read-only table of claimed media. The
 * default view action (from {@see HasTable}) opens the read-only infolist; no
 * create/edit action is offered.
 */
final class MediaTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(
                    TextColumn::make('name')
                        ->searchable()
                        ->sortable()
                        ->limit(40),
                    TextColumn::make('mime_type')
                        ->badge()
                        ->sortable(),
                    TextColumn::make('collection_name')
                        ->badge()
                        ->sortable(),
                    TextColumn::make('owner')
                        ->state(static fn (Media $record): string => $record->model_type !== ''
                            ? class_basename($record->model_type) . ' #' . $record->model_id
                            : '—'),
                    TextColumn::make('size')
                        ->formatStateUsing(static fn (int $state): string => Number::fileSize($state))
                        ->sortable(),
                    TextColumn::make('created_at')
                        ->dateTime()
                        ->sortable(),
                );
            },
            filters: static function (Collection $default_filters): void {
                $default_filters->push(
                    SelectFilter::make('mime_type')
                        ->options(static fn (): array => self::distinctOptions('mime_type')),
                    SelectFilter::make('collection_name')
                        ->options(static fn (): array => self::distinctOptions('collection_name')),
                    SelectFilter::make('model_type')
                        ->options(static fn (): array => self::ownerOptions()),
                );
            },
        );
    }

    /**
     * Distinct non-empty string values of a media column, as `value => value`. Cached for
     * `core.filament.tabs_counts_ttl_seconds` under the media table label, so a media write flushes it.
     * They come from the rows the list shows to who reads it.
     *
     * @return array<string, string>
     */
    private static function distinctOptions(string $column): array
    {
        return self::rememberOptions("filament_media_distinct_{$column}", static function () use ($column): array {
            $options = [];

            foreach (MediaResource::getEloquentQuery()->distinct()->orderBy($column)->pluck($column) as $value) {
                if (is_string($value) && $value !== '') {
                    $options[$value] = $value;
                }
            }

            return $options;
        });
    }

    /**
     * Distinct owner morph types, labelled by their short class name.
     *
     * @return array<string, string>
     */
    private static function ownerOptions(): array
    {
        return self::rememberOptions('filament_media_distinct_model_type', static function (): array {
            $options = [];

            foreach (MediaResource::getEloquentQuery()->distinct()->whereNotNull('model_type')->pluck('model_type') as $type) {
                if (is_string($type) && $type !== '') {
                    $options[$type] = class_basename($type);
                }
            }

            return $options;
        });
    }

    /**
     * @param  Closure(): array<string, string>  $compute
     * @return array<string, string>
     */
    private static function rememberOptions(string $key, Closure $compute): array
    {
        return resolve(LabelledCache::class)->remember(
            $key . PanelAbilities::keyOfTheReader(),
            [CacheLabel::table(new Media()->getTable())],
            max(1, (int) config('core.filament.tabs_counts_ttl_seconds', 60)),
            $compute,
        );
    }
}
