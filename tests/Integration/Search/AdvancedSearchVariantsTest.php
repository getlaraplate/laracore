<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Search\Contracts\IQueryIntentParser;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Laraplate\Core\Search\DTOs\AdvancedSearchResult;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\SearchStrategy;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use Laraplate\Core\Search\Enums\SearchMode;
use Laraplate\Core\Search\Services\AdvancedSearchService;
use Laraplate\Core\Search\Services\EnsembleSearchService;
use Laraplate\Core\Search\Services\FallbackSearchPlanner;
use Laraplate\Core\Search\Services\HeuristicReranker;
use Laraplate\Core\Search\Support\SearchDegradations;
use Laraplate\Core\Tests\Stubs\Search\DatedEngineBoundStubModel;
use Laraplate\Core\Tests\Stubs\Search\EngineBoundStubModel;
use Laraplate\Core\Tests\Stubs\Search\FixedSearchStrategyResolver;
use Laraplate\Core\Tests\Stubs\Search\FixedVariantAnchorScorer;
use Laraplate\Core\Tests\Stubs\Search\VariantIntentParserStub;
use Laraplate\Core\Tests\Support\FakeVectorProfile;

beforeEach(function (): void {
    FakeVectorProfile::none();
});

/**
 * An ensemble double that answers each query with its own ordered ids (paged like the real one) and records
 * every call; a query mapped to null throws.
 *
 * @param  array<string, list<string>|Closure(int): list<string>|null>  $lists  ids per keyword query; a closure receives how many times that query ran before
 * @param  list<array{query: string, plan: array<string, mixed>, page: int, perPage: int, filters: FiltersGroup|null}>  $calls
 */
function variants_ensemble(array $lists, array &$calls): EnsembleSearchService
{
    $ensemble = Mockery::mock(EnsembleSearchService::class);
    $ensemble->shouldReceive('search')->andReturnUsing(
        function (Model $model, string $query, array $plan, ?array $vector, int $page, int $perPage, ?FiltersGroup $filters = null) use ($lists, &$calls): AdvancedSearchResult {
            $runs = count(array_filter($calls, static fn (array $call): bool => $call['query'] === $query));
            $calls[] = ['query' => $query, 'plan' => $plan, 'page' => $page, 'perPage' => $perPage, 'filters' => $filters];
            $ids = array_key_exists($query, $lists) ? $lists[$query] : [];

            if ($ids === null) {
                throw new RuntimeException('engine down');
            }

            $ids = $ids instanceof Closure ? $ids($runs) : $ids;
            $hits = array_map(static fn (string $id): array => ['id' => $id, 'score' => 1.0, 'source' => []], array_slice($ids, ($page - 1) * $perPage, $perPage));

            return new AdvancedSearchResult($hits, count($ids), $page, $perPage, (int) ceil(count($ids) / $perPage), ['strategies_executed' => 1]);
        },
    );

    return $ensemble;
}

/**
 * @param  array<string, list<string>|Closure(int): list<string>|null>  $lists
 * @param  list<array{query: string, plan: array<string, mixed>, page: int, perPage: int, filters: FiltersGroup|null}>  $calls
 */
function variants_service(array $lists, array &$calls, IQueryIntentParser $parser, ?SearchStrategy $deep = null): AdvancedSearchService
{
    return new AdvancedSearchService(new FixedSearchStrategyResolver(intent_parser: $parser, deep: $deep), variants_ensemble($lists, $calls), app());
}

function variants_model(): EngineBoundStubModel
{
    $engine = Mockery::mock(ISearchEngine::class);
    $engine->shouldReceive('supportsOrchestratedSearch')->andReturnTrue();
    $engine->shouldReceive('supportsOrchestratedVectorSearch')->andReturnTrue();

    return new EngineBoundStubModel($engine);
}

function variants_scorer(?float $score, bool $available_when_probed = false): FixedVariantAnchorScorer
{
    $scorer = new FixedVariantAnchorScorer($score, $available_when_probed);
    app()->instance(IVariantAnchorScorer::class, $scorer);

    return $scorer;
}

/**
 * @param  list<array{query: string, plan: array<string, mixed>, page: int, perPage: int, filters: FiltersGroup|null}>  $calls
 * @return list<string>
 */
function variants_queries(array $calls): array
{
    return array_map(static fn (array $call): string => $call['query'], $calls);
}

it('searches the query alone when the setting is off, whatever variants the intent proposes', function (): void {
    config(['core.search.variants.enabled' => false]);
    $calls = [];
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);

    $result = variants_service(['solar panels' => ['a', 'b']], $calls, $parser)->search(variants_model(), 'solar panels', 1, 10);

    expect(variants_queries($calls))->toBe(['solar panels'])
        ->and($calls[0]['page'])->toBe(1)
        ->and($calls[0]['perPage'])->toBe(10)
        ->and($result->meta['search'])->not->toHaveKey('variants')
        ->and($result->meta['search'])->not->toHaveKey('variants_skipped');
});

it('runs each variant as a keyword search and fuses it with the original', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    $scorer = variants_scorer(0.9);
    $parser = new VariantIntentParserStub([
        ['query' => 'solar cells', 'source' => 'model'],
        ['query' => 'photovoltaic modules', 'source' => 'model'],
    ]);
    $lists = ['solar panels' => ['a', 'b'], 'solar cells' => ['c', 'a'], 'photovoltaic modules' => ['d']];

    $result = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 1, 10);

    expect(variants_queries($calls))->toBe(['solar panels', 'solar cells', 'photovoltaic modules'])
        ->and($calls[1]['plan']['retrieval']['use_vector'])->toBeFalse()
        ->and($calls[1]['plan']['ranking']['use_reranker'])->toBeFalse()
        ->and($calls[1]['plan']['retrieval']['use_fulltext'])->toBeTrue()
        ->and($calls[2]['plan']['retrieval']['use_vector'])->toBeFalse()
        ->and($calls[2]['plan']['ranking']['use_reranker'])->toBeFalse()
        ->and($result->ids())->toBe(['a', 'b', 'c', 'd'])
        ->and($result->hits[0]['score_details']['found_by'])->toBe(['solar panels', 'solar cells'])
        ->and($result->hits[3]['score_details']['found_by'])->toBe(['photovoltaic modules'])
        ->and($scorer->calls)->toBe([['query' => 'solar panels', 'ids' => []], ['query' => 'solar panels', 'ids' => ['c', 'd']]])
        ->and($result->meta['search']['variants'])->toBe([
            ['query' => 'solar cells', 'source' => 'model', 'hits' => 2, 'admitted' => 1],
            ['query' => 'photovoltaic modules', 'source' => 'model', 'hits' => 1, 'admitted' => 1],
        ])
        ->and($result->meta['search'])->not->toHaveKey('variants_skipped');
});

it('runs no variant when no anchor scorer is available and searches the original alone', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    variants_scorer(null);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);

    $result = variants_service(['solar panels' => ['a', 'b'], 'solar cells' => ['c', 'a']], $calls, $parser)
        ->search(variants_model(), 'solar panels', 2, 5);

    expect(variants_queries($calls))->toBe(['solar panels'])
        ->and([$calls[0]['page'], $calls[0]['perPage']])->toBe([2, 5])
        ->and($result->meta['search']['variants_skipped'])->toBe('unanchored')
        ->and($result->meta['search']['variants'])->toBe([['query' => 'solar cells', 'source' => 'model', 'hits' => 0, 'admitted' => 0]])
        ->and(app(SearchDegradations::class)->has(SearchDegradations::VARIANTS_UNANCHORED))->toBeTrue();
});

it('returns the original order unfused when the scorer is available but cannot rate the variant-only hits', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    variants_scorer(null, available_when_probed: true);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);

    $result = variants_service(['solar panels' => ['a', 'b', 'c'], 'solar cells' => ['c', 'd']], $calls, $parser)
        ->search(variants_model(), 'solar panels', 1, 10);

    expect(variants_queries($calls))->toBe(['solar panels', 'solar cells'])
        ->and($result->ids())->toBe(['a', 'b', 'c'])
        ->and($result->total)->toBe(3)
        ->and($result->meta['search']['variants_skipped'])->toBe('unanchored')
        ->and($result->meta['search']['variants'])->toBe([['query' => 'solar cells', 'source' => 'model', 'hits' => 2, 'admitted' => 0]])
        ->and(app(SearchDegradations::class)->has(SearchDegradations::VARIANTS_UNANCHORED))->toBeTrue();
});

it('returns the original hits when a variant search throws', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);

    $result = variants_service(['solar panels' => ['a', 'b'], 'solar cells' => null], $calls, $parser)
        ->search(variants_model(), 'solar panels', 1, 10);

    expect($result->ids())->toBe(['a', 'b'])
        ->and($result->meta['search']['variants'])->toBe([['query' => 'solar cells', 'source' => 'model', 'hits' => 0, 'admitted' => 0]])
        ->and($result->meta['search']['degraded_reason'])->toBe(SearchDegradations::VARIANT_FAILED)
        ->and(app(SearchDegradations::class)->has(SearchDegradations::VARIANT_FAILED))->toBeTrue();
});

it('does not run a variant equal to the query up to case and spaces', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub([
        ['query' => 'Solar  PANELS', 'source' => 'model'],
        ['query' => 'solar cells', 'source' => 'model'],
    ]);

    variants_service(['solar panels' => ['a']], $calls, $parser)->search(variants_model(), 'solar panels', 1, 10);

    expect(variants_queries($calls))->toBe(['solar panels', 'solar cells']);
});

it('searches as before when no variant is left after removing the duplicates of the query', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    $parser = new VariantIntentParserStub([['query' => 'SOLAR panels', 'source' => 'model']]);

    $result = variants_service(['solar panels' => ['a']], $calls, $parser)->search(variants_model(), 'solar panels', 2, 5);

    expect(variants_queries($calls))->toBe(['solar panels'])
        ->and($calls[0]['page'])->toBe(2)
        ->and($calls[0]['perPage'])->toBe(5)
        ->and($result->meta['search'])->not->toHaveKey('variants');
});

it('pages the fused list: page 2 continues the fused order without repeating page 1', function (): void {
    config(['core.search.variants.enabled' => true]);
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);
    $lists = ['solar panels' => ['a', 'b', 'c'], 'solar cells' => ['d', 'b', 'e']];
    $calls = [];

    $whole = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 1, 4);
    $first = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 1, 2);
    $calls = [];
    $second = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 2, 2);

    expect($second->ids())->toBe(array_slice($whole->ids(), 2, 2))
        ->and(array_intersect($second->ids(), $first->ids()))->toBe([])
        ->and($second->page)->toBe(2)
        ->and($second->perPage)->toBe(2)
        ->and($second->total)->toBe(5)
        ->and($second->totalPages)->toBe(3)
        ->and(array_map(static fn (array $call): array => [$call['page'], $call['perPage']], $calls))->toBe([[1, 30], [1, 30]]);
});

it('never repeats or loses a hit across pages when a variant ranks high a document deep in the original', function (array $asked): void {
    config(['core.search.variants.enabled' => true]);
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);
    $lists = ['solar panels' => ['a', 'b', 'z', 'y', 'w', 'v'], 'solar cells' => ['z', 'd', 'e', 'f']];
    $pages = [];

    foreach ($asked as $page) {
        $calls = [];
        $pages[$page] = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', $page, 2)->ids();
    }

    ksort($pages);
    $concatenated = array_merge(...array_values($pages));

    expect($concatenated)->toBe(['z', 'a', 'b', 'y', 'w', 'v'])
        ->and(array_unique($concatenated))->toBe($concatenated);
})->with([
    'pages in order' => [[1, 2, 3]],
    'last page first' => [[3, 1, 2]],
]);

it('sends the anchor scorer at most max variants times depth hits whatever the page', function (int $page): void {
    config(['core.search.variants.enabled' => true, 'core.search.variants.max' => 2, 'core.search.variants.depth' => 3]);
    $scorer = variants_scorer(0.9);
    $parser = new VariantIntentParserStub([
        ['query' => 'solar cells', 'source' => 'model'],
        ['query' => 'photovoltaic modules', 'source' => 'model'],
    ]);
    $ids = static fn (string $prefix, int $count): array => array_map(static fn (int $index): string => $prefix . $index, range(1, $count));
    $lists = ['solar panels' => $ids('o', 60), 'solar cells' => $ids('c', 40), 'photovoltaic modules' => $ids('p', 40)];
    $calls = [];

    variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', $page, 10);
    $scored = array_merge(...array_map(static fn (array $call): array => $call['ids'], $scorer->calls));

    expect($scored)->toHaveCount(6)
        ->and(array_map(static fn (array $call): array => [$call['page'], $call['perPage']], $calls))->toBe([[1, max(3, $page * 10)], [1, 3], [1, 3]]);
})->with([1, 5]);

it('serves a page beyond the fused head from the rest of the original list', function (): void {
    config(['core.search.variants.enabled' => true, 'core.search.variants.depth' => 2]);
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);
    $lists = ['solar panels' => ['o1', 'o2', 'o3', 'o4', 'o5', 'o6', 'o7', 'o8'], 'solar cells' => ['v1', 'v2', 'o5']];
    $calls = [];

    $first = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 1, 2);
    $second = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 2, 2);
    $calls = [];
    $third = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 3, 2);

    expect($first->ids())->toBe(['o1', 'o2'])
        ->and($second->ids())->toBe(['v1', 'o3'])
        ->and($third->ids())->toBe(['o4', 'o5'])
        ->and($third->hits[1]['score_details']['found_by'])->toBe(['solar panels'])
        ->and($third->hits[1]['score_details']['variant_fusion']['original_rank'])->toBe(5)
        ->and($third->total)->toBe(8)
        ->and(array_map(static fn (array $call): array => [$call['page'], $call['perPage']], $calls))->toBe([[1, 6], [1, 2]]);
});

it('lets one variant take at most its share of every page', function (int $per_page): void {
    config(['core.search.variants.enabled' => true]);
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);
    $variant_only = ['v1', 'v2', 'v3', 'v4', 'v5', 'v6', 'v7', 'v8'];
    $lists = ['solar panels' => ['o1', 'o2', 'o3', 'o4', 'o5'], 'solar cells' => $variant_only];
    $calls = [];

    $first = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 1, $per_page);
    $second = variants_service($lists, $calls, $parser)->search(variants_model(), 'solar panels', 2, $per_page);

    expect(array_intersect($first->ids(), $second->ids()))->toBe([])
        ->and($second->ids())->toContain('o' . ($per_page + 1))
        ->and(count(array_intersect($first->ids(), $variant_only)))->toBeLessThanOrEqual(1)
        ->and(count(array_intersect($second->ids(), $variant_only)))->toBeLessThanOrEqual(1);
})->with([2, 4]);

it('runs the variants a caller passes even when their options are disabled', function (): void {
    config(['core.search.variants.enabled' => false]);
    $calls = [];
    variants_scorer(0.9);

    $result = variants_service(['solar panels' => ['a'], 'solar cells' => ['b']], $calls, new VariantIntentParserStub)->search(
        variants_model(),
        'solar panels',
        1,
        10,
        variants: [new QueryVariant('solar cells', 'caller')],
        variantOptions: new VariantFusionOptions(false, 3, 1.0, 0.5, 0.3, 0.5, 30),
    );

    expect(variants_queries($calls))->toBe(['solar panels', 'solar cells'])
        ->and($result->ids())->toBe(['a', 'b'])
        ->and($result->meta['search']['variants'])->toBe([['query' => 'solar cells', 'source' => 'caller', 'hits' => 1, 'admitted' => 1]]);
});

it('searches the words of the user and runs the expansion as a variant when the setting is on', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub(expanded: 'solar panels photovoltaic');

    $result = variants_service(['solar panels' => ['a'], 'solar panels photovoltaic' => ['b']], $calls, $parser)
        ->search(variants_model(), 'solar panels', 1, 10);

    expect(variants_queries($calls))->toBe(['solar panels', 'solar panels photovoltaic'])
        ->and($result->meta['search']['variants'])->toBe([['query' => 'solar panels photovoltaic', 'source' => 'expansion', 'hits' => 1, 'admitted' => 1]]);
});

it('runs every variant under the filters of the date attempt the original applied', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub(
        [['query' => 'solar cells', 'source' => 'model'], ['query' => 'photovoltaic modules', 'source' => 'model']],
        dateRange: ['from' => '2024-01-01', 'to' => '2024-12-31'],
    );
    $engine = Mockery::mock(ISearchEngine::class);
    $engine->shouldReceive('supportsOrchestratedSearch')->andReturnTrue();
    $engine->shouldReceive('supportsOrchestratedVectorSearch')->andReturnTrue();
    $status = new FiltersGroup([new Filter('status', 'published', FilterOperator::Equals)]);

    $result = variants_service(['solar panels' => ['a'], 'solar cells' => ['b'], 'photovoltaic modules' => ['c']], $calls, $parser)
        ->search(new DatedEngineBoundStubModel($engine, 'published_at'), 'solar panels', 1, 10, $status);

    expect($calls)->toHaveCount(3)
        ->and($result->meta['date_filter']['applied'])->toBeTrue()
        ->and($calls[0]['filters'])->toBeInstanceOf(FiltersGroup::class)
        ->and($calls[0]['filters'])->not->toBe($status)
        ->and($calls[1]['filters'])->toEqual($calls[0]['filters'])
        ->and($calls[2]['filters'])->toEqual($calls[0]['filters']);
});

it('judges the fused hits and retries the original only, fusing again with the variant lists already fetched', function (): void {
    config(['core.search.variants.enabled' => true]);
    $calls = [];
    variants_scorer(0.9);
    $parser = new VariantIntentParserStub([['query' => 'solar cells', 'source' => 'model']]);
    $deep = new SearchStrategy(
        applied_mode: SearchMode::Deep,
        planner: new FallbackSearchPlanner,
        reranker: new HeuristicReranker,
        intent_parser: $parser,
        max_retries: 1,
    );
    $lists = [
        'solar panels' => static fn (int $runs): array => $runs === 0 ? ['a'] : ['a', 'c', 'd', 'e', 'f'],
        'solar cells' => ['b'],
    ];

    $result = variants_service($lists, $calls, $parser, $deep)->search(variants_model(), 'solar panels', 1, 10, mode: SearchMode::Deep, retries: 1);

    expect(variants_queries($calls))->toBe(['solar panels', 'solar cells', 'solar panels'])
        ->and($result->meta['search']['retries_used'])->toBe(1)
        ->and($result->ids())->toContain('b', 'f')
        ->and($result->ids())->toHaveCount(6);
});
