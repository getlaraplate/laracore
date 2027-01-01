<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Widgets;

use Exception;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Laraplate\Core\Contracts\ISearchableModel;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Services\ElasticsearchService;
use Laravel\Scout\EngineManager;
use Override;
use Throwable;

final class SearchEngineHealthTableWidget extends Widget
{
    /**
     * Cache TTL in seconds. Shown in widget heading so users know data is refreshed about every this period.
     */
    private const int CACHE_TTL_SECONDS = 300;

    #[Override]
    protected string $view = 'core::filament.widgets.search-engine-health';

    #[Override]
    protected int|string|array $columnSpan = 'full';

    #[Override]
    protected static ?int $sort = 51;

    /**
     * Rendered only by the CacheHealth page, which lists it explicitly; kept out of
     * panel discovery so the dashboard does not pick it up.
     */
    #[Override]
    protected static bool $isDiscovered = false;

    public static function canView(): bool
    {
        return PanelAbilities::isSuperAdmin();
    }

    protected function getViewData(): array
    {
        $cache_key = 'filament_search_engine_health_widget';
        $cache_ttl = self::CACHE_TTL_SECONDS;
        $cached = Cache::remember($cache_key, $cache_ttl, fn (): array => $this->fetchSearchEngineData());

        $cached['cache_minutes'] = (int) ceil($cache_ttl / 60);

        return $cached;
    }

    /**
     * @return array{driver: string|null, version: string|null, models: array<int, array>, error: string|null}
     */
    private function fetchSearchEngineData(): array
    {
        $data = [
            'driver' => null,
            'version' => null,
            'models' => [],
            'error' => null,
        ];

        try {
            $engine = resolve(EngineManager::class)->engine();
            $data['driver'] = config('scout.driver', 'unknown');
            $data['version'] = $this->serverVersion();

            $modelData = [];

            foreach (models() as $model) {
                if (! is_a($model, ISearchableModel::class, true)) {
                    continue;
                }

                $instance = new $model();
                $documents = 0;
                $index_exists = false;

                if ($engine instanceof ISearchEngine) {
                    try {
                        $index_exists = $engine->checkIndex($instance);
                    } catch (Throwable) {
                        $index_exists = false;
                    }

                    try {
                        $documents = $index_exists ? $this->countDocuments($engine, $instance) : 0;
                    } catch (Throwable) {
                        $documents = 0;
                    }
                }

                $modelData[] = [
                    'name' => class_basename($model),
                    'full_name' => $model,
                    'searchable_as' => $instance->searchableAs(),
                    'count' => $this->countRecords($model),
                    'index_exists' => $index_exists,
                    'documents' => $documents,
                ];
            }

            $data['models'] = $modelData;
        } catch (Exception $exception) {
            $data['error'] = $exception->getMessage();
        }

        return $data;
    }

    /**
     * The search server version shown next to the driver name, when the engine exposes one.
     */
    private function serverVersion(): ?string
    {
        if (config('scout.driver') === 'elasticsearch') {
            return ElasticsearchService::getInstance()->serverVersion();
        }

        return null;
    }

    /**
     * The number of rows the index should hold: the rows `scout:import` reaches through
     * makeAllSearchableQuery(), which lifts scopes such as LocaleScope that `query()` keeps.
     *
     * @param  class-string<Model&ISearchableModel>  $model
     */
    private function countRecords(string $model): int
    {
        return $model::makeAllSearchableQuery()->count();
    }

    /**
     * The number of documents in the model's index. Elasticsearch is asked through the
     * `_count` API, since a search reports at most 10,000 hits and its cluster stats
     * hold no per-index figures; other engines report the total of an empty search.
     */
    private function countDocuments(ISearchEngine $engine, Model $model): int
    {
        if (config('scout.driver') === 'elasticsearch') {
            $response = ElasticsearchService::getInstance()->client->count(['index' => $model->searchableAs()]);

            return (int) ($response->asArray()['count'] ?? 0);
        }

        return (int) $engine->getTotalCount($engine->search($model::search('')));
    }
}
