<?php

declare(strict_types=1);

namespace Laraplate\Core\Providers;

use Elastic\ScoutDriverPlus\Engine as BaseElasticsearchEngine;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laraplate\Core\Search\Contracts\IQueryIntentParser;
use Laraplate\Core\Search\Contracts\IReranker;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Search\Contracts\ISearchMaintenanceGuard;
use Laraplate\Core\Search\Contracts\ISearchPlanner;
use Laraplate\Core\Search\Contracts\ISearchStrategyResolver;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Laraplate\Core\Search\Contracts\IVectorProfileProvider;
use Laraplate\Core\Search\Contracts\IVectorSearchAvailability;
use Laraplate\Core\Search\Engines\CollectionEngine;
use Laraplate\Core\Search\Engines\DatabaseEngine;
use Laraplate\Core\Search\Engines\ElasticsearchEngine;
use Laraplate\Core\Search\Engines\TypesenseEngine;
use Laraplate\Core\Search\Extensions\ExtensionRegistry;
use Laraplate\Core\Search\Services\AdvancedSearchService;
use Laraplate\Core\Search\Services\CoreSearchStrategyResolver;
use Laraplate\Core\Search\Services\FallbackSearchPlanner;
use Laraplate\Core\Search\Services\HeuristicReranker;
use Laraplate\Core\Search\Services\NullSearchMaintenanceGuard;
use Laraplate\Core\Search\Services\NullVariantAnchorScorer;
use Laraplate\Core\Search\Services\NullVectorProfileProvider;
use Laraplate\Core\Search\Services\RetrievalTuningProfile;
use Laraplate\Core\Search\Services\SimpleQueryIntentParser;
use Laraplate\Core\Search\Services\VectorSearchAvailability;
use Laraplate\Core\Search\Support\SearchDegradations;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\DatabaseEngine as BaseDatabaseEngine;
use Laravel\Scout\Engines\TypesenseEngine as BaseTypesenseEngine;

/**
 * Extended search service provider.
 *
 * Adds support for vector search, ensemble retrieval, reranking,
 * and custom features on top of Laravel Scout.
 * Registers fallback implementations that the AI module can override.
 */
final class SearchServiceProvider extends ServiceProvider
{
    public array $bindings = [
        BaseDatabaseEngine::class => DatabaseEngine::class,
        BaseElasticsearchEngine::class => ElasticsearchEngine::class,
        BaseTypesenseEngine::class => TypesenseEngine::class,
    ];

    /**
     * Register services in the container.
     */
    public function register(): void
    {
        $this->app->make(EngineManager::class)->extend('database', fn (Application $app): DatabaseEngine => $app->make(DatabaseEngine::class));
        $this->app->make(EngineManager::class)->extend('collection', static fn (): CollectionEngine => new CollectionEngine());

        $this->app->singleton(ISearchEngine::class, static fn (Application $app) => $app->make(EngineManager::class)->engine());

        $this->app->alias(ISearchEngine::class, 'search');

        $this->app->singletonIf(IReranker::class, HeuristicReranker::class);
        $this->app->singletonIf(IVectorProfileProvider::class, NullVectorProfileProvider::class);
        $this->app->singletonIf(IVectorSearchAvailability::class, VectorSearchAvailability::class);
        $this->app->singletonIf(ISearchPlanner::class, FallbackSearchPlanner::class);
        $this->app->singletonIf(IQueryIntentParser::class, SimpleQueryIntentParser::class);
        $this->app->singletonIf(ISearchStrategyResolver::class, CoreSearchStrategyResolver::class);
        $this->app->singletonIf(ISearchMaintenanceGuard::class, NullSearchMaintenanceGuard::class);
        $this->app->singletonIf(IVariantAnchorScorer::class, NullVariantAnchorScorer::class);
        $this->app->scoped(SearchDegradations::class);
        $this->app->singleton(RetrievalTuningProfile::class);
        $this->app->singleton(AdvancedSearchService::class);
        $this->app->singleton(ExtensionRegistry::class);
    }
}
