<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Services;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Search\Contracts\ISearchStrategyResolver;
use Laraplate\Core\Search\Contracts\ITextEmbedder;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Laraplate\Core\Search\Contracts\IVectorSearchAvailability;
use Laraplate\Core\Search\DTOs\AdvancedSearchResult;
use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\SearchStrategy;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use Laraplate\Core\Search\DTOs\VectorAvailability;
use Laraplate\Core\Search\DTOs\VectorProfile;
use Laraplate\Core\Search\Enums\QueryClass;
use Laraplate\Core\Search\Enums\SearchMode;
use Laraplate\Core\Search\Enums\TextMatchPreference;
use Laraplate\Core\Search\Support\DefaultSearchFilters;
use Laraplate\Core\Search\Support\QueryDateFilter;
use Laraplate\Core\Search\Support\SearchDegradations;
use Laraplate\Core\Search\Support\SearchStageTimings;
use Laraplate\Core\Search\Support\VectorProfileContext;
use Throwable;

final readonly class AdvancedSearchService
{
    public function __construct(
        private ISearchStrategyResolver $strategies,
        private EnsembleSearchService $ensemble_search,
        private Application $app,
        private ?RetrievalTuningProfile $tuning = null,
        private ?IVectorSearchAvailability $vector_availability = null,
        private ?DateExpressionResolver $dates = null,
    ) {}

    public function available(?Model $model = null): bool
    {
        $engine = $model instanceof Model ? $this->engineFor($model) : null;

        if (! $engine instanceof ISearchEngine) {
            return false;
        }

        return $engine->supportsOrchestratedSearch();
    }

    /**
     * With the `search.debug_timings` setting on, `meta['timings']` reports the milliseconds spent in the
     * intent parser, the planner, the query embedding and the ensemble (rerank included), plus the total.
     *
     * The components come from the strategy the resolver picks for `$mode`, per call: `meta['search']` reports
     * the mode asked for, the mode applied, why they differ (`degraded_reason`) and `retries_used`.
     *
     * `$withheld_reason` is set by a caller that already decided the request may not spend what it asked for
     * (the rate limit): the search runs as `fast` and reports the reason as `degraded_reason`.
     *
     * `$retries` is how many times the caller lets a poor result be searched again, capped by the strategy
     * (`max_retries`, zero for `fast`). A retry is judged by {@see SearchQualityEvaluator} and is not the same
     * query again: see {@see self::relaxedPlan()}.
     *
     * The keyword search runs without the request words of the locale ("find me", "articoli su"), the vector
     * search on the whole question: see {@see SearchQueryAnalyzer::withoutRequestWords()}. The query class that
     * picks the tuning is read from the whole query, which is the shape of the question.
     *
     * The model's default search filters ({@see \Laraplate\Core\Contracts\ProvidesDefaultSearchFilters}) are joined to
     * `$filters` here, ahead of them, so every caller of this service keeps out of the engine hits what the basic
     * search path keeps out: see {@see DefaultSearchFilters}. A caller passes only its own filters. On a host of
     * extenders, `$hostRows` replaces the exclusion of the rows its extenders own: see {@see DefaultSearchFilters::merge()}.
     *
     * A date the query names becomes a filter on the date field the model declares (`searchDateField()`), and
     * `meta['date_filter']` reports it: see {@see self::searchWithDates()}. A model that declares none, a query
     * that names no date, and a request that filters on the date field itself search as they always did.
     *
     * The query may also run as variants, rewordings searched beside it and fused with it by rank: see
     * {@see self::queryVariants()} for where they come from and {@see self::fusedWithVariants()} for the fusion.
     * `meta['search']['variants']` reports each variant that ran. With no variant to run the search is the one
     * described above, unchanged.
     *
     * @param  array<int, \Laraplate\Core\Casts\Sort>  $sort
     * @param  list<QueryVariant>|null  $variants  the caller's own variants: they run whatever the `search.variants.enabled` setting says
     */
    public function search(
        Model $model,
        string $query,
        int $page,
        int $perPage,
        ?FiltersGroup $filters = null,
        array $sort = [],
        TextMatchPreference|string|null $matching = null,
        array $matchingOptions = [],
        SearchMode $mode = SearchMode::Fast,
        ?int $retries = null,
        ?string $withheld_reason = null,
        Filter|FiltersGroup|null $hostRows = null,
        ?array $variants = null,
        ?VariantFusionOptions $variantOptions = null,
    ): AdvancedSearchResult {
        $degradations = $this->app->make(SearchDegradations::class);
        $degradations->reset();
        $strategy = $this->strategyFor($mode, $withheld_reason);
        $timings = (bool) config('core.search.debug_timings', false) ? new SearchStageTimings() : null;
        $engine = $this->engineFor($model);

        if (! $engine instanceof ISearchEngine || ! $engine->supportsOrchestratedSearch()) {
            $meta = ['unsupported_driver' => true, 'search' => $this->searchMeta($mode, $strategy)];

            if ($timings instanceof SearchStageTimings) {
                $meta['timings'] = $timings->toMeta();
            }

            return AdvancedSearchResult::empty($page, $perPage, $meta);
        }

        $intent = $this->stage($timings, SearchStageTimings::INTENT, fn (): array => $strategy->intent_parser->parse($query));
        $variant_options = $variants !== null ? ($variantOptions ?? VariantFusionOptions::fromConfig()) : VariantFusionOptions::fromConfig();
        $query_variants = $this->queryVariants($intent, $query, $variants, $variant_options);
        $variant_meta = [];

        if ($query_variants !== [] && ! $this->anchorScorerAvailable($model, $query)) {
            $degradations->note(SearchDegradations::VARIANTS_UNANCHORED);
            $variant_meta = [
                'variants' => array_map(static fn (QueryVariant $variant): array => ['query' => $variant->query, 'source' => $variant->source, 'hits' => 0, 'admitted' => 0], $query_variants),
                'variants_skipped' => 'unanchored',
            ];
            $query_variants = [];
        }

        $search_query = $query_variants === [] ? $this->expandedQuery($intent, $query) : $query;
        $depth = max(1, $variant_options->depth);
        [$ensemble_page, $ensemble_per_page] = $query_variants === [] ? [$page, $perPage] : [1, max($depth, $page * $perPage)];
        $plan = $this->stage($timings, SearchStageTimings::PLAN, fn (): array => $strategy->planner->safePlan($query));
        $plan['intent'] = $intent;
        $plan['retrieval']['size'] = $perPage;
        $date_filter = $this->dateFilterFor($model, $intent, $plan, $filters, $perPage);
        $engine_filters = DefaultSearchFilters::merge($model, $filters, $hostRows);
        $run = function (array $plan, string $search_query) use ($model, $engine, $strategy, $query, $ensemble_page, $ensemble_per_page, $engine_filters, $sort, $matching, $matchingOptions, $timings, $date_filter): array {
            $plan = $this->applyEngineCapabilities($engine, $plan);
            $text_match = app(TextMatchOptionsResolver::class)->resolve($search_query, $matching, $matchingOptions);
            $plan = $this->tuningProfile()->apply($plan, QueryClass::fromAnalysis($text_match->analysis));
            $availability = $this->vectorAvailability($model, $plan, $strategy);
            $vector = $availability->available ? $this->resolveVector($query, $plan, $strategy, $timings) : null;
            $keyword_query = app(SearchQueryAnalyzer::class)->withoutRequestWords($search_query, LocaleContext::get());

            $ensemble = fn (?FiltersGroup $attempt_filters, string $attempt_query): AdvancedSearchResult => $this->ensemble_search->search(
                model: $model,
                query: $attempt_query,
                plan: $plan,
                vector: $vector,
                page: $ensemble_page,
                perPage: $ensemble_per_page,
                filters: $attempt_filters,
                sort: $sort,
                textMatch: $attempt_query === $search_query ? $text_match : app(TextMatchOptionsResolver::class)->resolve($attempt_query, $matching, $matchingOptions),
                reranker: $strategy->reranker,
            );

            [$result, $applied_filters] = $this->stage($timings, SearchStageTimings::ENSEMBLE, fn (): array => $this->searchWithDates($date_filter, $ensemble, $engine_filters, $keyword_query));

            return [$result, $availability, $plan, $applied_filters];
        };

        [$result, $availability, $used_plan, $applied_filters] = $run($plan, $search_query);
        $fuse = null;

        if ($query_variants !== []) {
            $variant_lists = $this->variantLists($model, $query_variants, $used_plan, $applied_filters, $depth, $sort, $matching, $matchingOptions);
            $anchor_scores = [];
            $fuse = function (AdvancedSearchResult $original) use ($model, $query, $variant_lists, &$anchor_scores, $variant_options, $page, $perPage, $depth): array {
                return $this->fusedWithVariants($model, $query, $original, $variant_lists, $anchor_scores, $variant_options, $page, $perPage, $depth);
            };
            [$result, $variant_meta] = $fuse($result);
        }

        $retries_used = 0;
        $max_retries = min(max(0, $retries ?? 0), $strategy->max_retries);
        $judge = new SearchQualityEvaluator;

        while ($retries_used < $max_retries && $judge->shouldRetry($judge->evaluate($result->hits), $retries_used + 1, $used_plan)) {
            [$retry, $retry_availability, $retry_plan] = $run($this->relaxedPlan($plan, $perPage, $strategy), $query);
            $retry_variant_meta = $variant_meta;

            if ($fuse instanceof Closure) {
                [$retry, $retry_variant_meta] = $fuse($retry);
            }

            $retries_used++;

            if (count($retry->hits) >= count($result->hits)) {
                [$result, $availability, $used_plan, $variant_meta] = [$retry, $retry_availability, $retry_plan, $retry_variant_meta];
            }
        }

        $meta = $availability->available ? $result->meta : [...$result->meta, 'vector_disabled' => $availability->reason];
        $meta['search'] = [...$this->searchMeta($mode, $strategy, $retries_used, $degradations->first()), ...$variant_meta];

        if ($timings instanceof SearchStageTimings) {
            $meta['timings'] = $timings->toMeta();
        }

        return new AdvancedSearchResult(
            hits: $result->hits,
            total: $result->total,
            page: $result->page,
            perPage: $result->perPage,
            totalPages: $result->totalPages,
            meta: $meta,
        );
    }

    /**
     * Runs the ensemble under the date filter of the query: each interval in turn, the date words taken out of
     * the keyword query, until a run finds enough hits; then once more without a date filter and with the date
     * words kept. `$search_query` is the keyword query, the request words already out. An engine that cannot filter on the declared field (it refuses the filter) gets the search without
     * the date, never an error. With no date filter this is the plain ensemble call.
     *
     * Returns the result and the filters of the run that gave it: those of the date attempt applied, else
     * `$filters` unchanged. The variants of the query run under them, never with date attempts of their own.
     *
     * @param  Closure(?FiltersGroup, string): AdvancedSearchResult  $ensemble
     * @return array{0: AdvancedSearchResult, 1: ?FiltersGroup}
     */
    private function searchWithDates(?QueryDateFilter $date_filter, Closure $ensemble, ?FiltersGroup $filters, string $search_query): array
    {
        if (! $date_filter instanceof QueryDateFilter) {
            return [$ensemble($filters, $search_query), $filters];
        }

        $dated_query = $this->dateResolver()->withoutDateExpressions($search_query, LocaleContext::get());
        $dated_query = $dated_query !== '' ? $dated_query : $search_query;
        $widened = count($date_filter->intervals);
        $reason = null;

        foreach (array_keys($date_filter->intervals) as $attempt) {
            $attempt_filters = $date_filter->filters($attempt, $filters);

            try {
                $result = $ensemble($attempt_filters, $dated_query);
            } catch (InvalidArgumentException $exception) {
                Log::warning('The search engine cannot filter on the search date field; searching without the date', [
                    'field' => $date_filter->field,
                    'error' => $exception->getMessage(),
                ]);
                $widened = $attempt;
                $reason = QueryDateFilter::FIELD_NOT_FILTERABLE;

                break;
            }

            if ($date_filter->isEnough($result->total)) {
                return [$this->withMeta($result, ['date_filter' => $date_filter->appliedMeta($attempt)]), $attempt_filters];
            }
        }

        return [$this->withMeta($ensemble($filters, $search_query), ['date_filter' => $date_filter->unappliedMeta($widened, $reason)]), $filters];
    }

    /**
     * The variants to run beside the query; an empty list runs the query alone.
     *
     * Variants a caller passes run whatever `enabled` says: passing them is the caller's own switch. Otherwise
     * they come from the intent (`variants`) and run only with the `search.variants.enabled` setting on; then the
     * intent expansion, when it differs from the query, is one more variant (source `expansion`) instead of
     * replacing the query. Either way {@see QueryVariant::listFrom()} drops empty queries, the query itself and
     * duplicates (up to case and spaces) and keeps at most `maxVariants`.
     *
     * @param  array<string, mixed>  $intent
     * @param  list<QueryVariant>|null  $explicit
     * @return list<QueryVariant>
     */
    private function queryVariants(array $intent, string $query, ?array $explicit, VariantFusionOptions $options): array
    {
        if ($explicit !== null) {
            $raw = array_map(static fn (QueryVariant $variant): array => ['query' => $variant->query, 'source' => $variant->source], $explicit);

            return QueryVariant::listFrom($raw, $query, $options->maxVariants);
        }

        if (! $options->enabled) {
            return [];
        }

        $raw = is_array($intent['variants'] ?? null) ? array_values($intent['variants']) : [];
        $expanded = $this->expandedQuery($intent, $query);

        if ($expanded !== $query) {
            $raw[] = ['query' => $expanded, 'source' => 'expansion'];
        }

        return QueryVariant::listFrom($raw, $query, $options->maxVariants);
    }

    /**
     * Searches each variant once, keyword only: no vector, no reranker, the request words out, its own text
     * matching, page 1 of `$depth` hits whatever page the search asked for, under `$filters` (those the original ran with, its date attempt
     * included). A variant that throws is logged, noted as {@see SearchDegradations::VARIANT_FAILED} and counts
     * as an empty list, so a variant never fails the search.
     *
     * @param  list<QueryVariant>  $variants
     * @param  array<string, mixed>  $plan  the plan the original ran with
     * @param  array<int, \Laraplate\Core\Casts\Sort>  $sort
     * @param  array<string, mixed>  $matching_options
     * @return list<array{variant: QueryVariant, hits: list<array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}>}>
     */
    private function variantLists(Model $model, array $variants, array $plan, ?FiltersGroup $filters, int $depth, array $sort, TextMatchPreference|string|null $matching, array $matching_options): array
    {
        $plan['retrieval'] = [...$this->planSection($plan, 'retrieval'), 'use_vector' => false, 'use_fulltext' => true];
        $plan['ranking'] = [...$this->planSection($plan, 'ranking'), 'use_reranker' => false];
        $lists = [];

        foreach ($variants as $variant) {
            try {
                $hits = $this->ensemble_search->search(
                    model: $model,
                    query: app(SearchQueryAnalyzer::class)->withoutRequestWords($variant->query, LocaleContext::get()),
                    plan: $plan,
                    vector: null,
                    page: 1,
                    perPage: $depth,
                    filters: $filters,
                    sort: $sort,
                    textMatch: app(TextMatchOptionsResolver::class)->resolve($variant->query, $matching, $matching_options),
                )->hits;
            } catch (Throwable $exception) {
                Log::warning('A query variant search failed; fusing without it', ['source' => $variant->source, 'error' => $exception->getMessage()]);
                $this->app->make(SearchDegradations::class)->note(SearchDegradations::VARIANT_FAILED);
                $hits = [];
            }

            $lists[] = ['variant' => $variant, 'hits' => $hits];
        }

        return $lists;
    }

    /**
     * Fuses the original result with the variant lists at a fixed depth, then cuts the requested page, so every
     * page reads the same order and pages never repeat or skip a hit.
     *
     * The head is {@see VariantFusion::fuse()} over the first `$depth` original hits and the variant lists (each
     * at most `$depth` hits), with room for every document it can admit, so it does not depend on the page. Each
     * variant may take at most its share of every page-sized chunk of the head. The tail is the rest of the original
     * (page 1 of `max($depth, $page * $per_page)` hits) in its own order, without the documents of the head: see
     * {@see VariantFusion::tail()}. The page is cut from head then tail. `total` is the larger of the original
     * total and the head plus the tail fetched for this page: it is the same for every page while the original
     * has at most `$depth` hits, and otherwise it can grow, by at most the variant-only hits of the head, on the
     * pages deep enough to fetch the end of the original.
     *
     * Only the variant-only hits of the head (those not among the first `$depth` original hits) are rated against
     * the user's query by {@see IVariantAnchorScorer}, so at most `maxVariants × $depth` hits whatever the page,
     * each once per search (`$anchor_scores` keeps the scores between a first fusion and the fusion after a
     * retry). A scorer that answers null (or throws) here, although it answered the probe, leaves the original
     * result unfused, cut to the page: `variants_skipped` reports it and
     * {@see SearchDegradations::VARIANTS_UNANCHORED} notes it.
     *
     * @param  list<array{variant: QueryVariant, hits: list<array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}>}>  $variant_lists
     * @param  array<string, float>|null  $anchor_scores  the scores known so far, null once the scorer answered null
     * @return array{0: AdvancedSearchResult, 1: array{variants: list<array{query: string, source: string, hits: int, admitted: int}>, variants_skipped?: string}}
     */
    private function fusedWithVariants(Model $model, string $query, AdvancedSearchResult $original, array $variant_lists, ?array &$anchor_scores, VariantFusionOptions $options, int $page, int $per_page, int $depth): array
    {
        $head_original = array_slice($original->hits, 0, $depth);
        $anchor_scores = $this->anchorScores($model, $query, $head_original, $variant_lists, $anchor_scores);

        if ($anchor_scores === null) {
            $fused = ['hits' => $original->hits, 'admitted' => []];
            $total = $original->total;
        } else {
            $rrf_k = config('search.ensemble.rrf_k', 60);
            $rrf_k = is_numeric($rrf_k) ? (int) $rrf_k : 60;
            $head = VariantFusion::fuse($head_original, $query, $variant_lists, $anchor_scores, $options, $this->documentCount($head_original, $variant_lists), $per_page, $rrf_k);
            $head_ids = array_map(static fn (array $hit): string => $hit['id'], $head['hits']);
            $fused = ['hits' => [...$head['hits'], ...VariantFusion::tail($original->hits, $query, $depth, $head_ids, $options, $rrf_k)], 'admitted' => $head['admitted']];
            $total = max($original->total, count($fused['hits']));
        }

        /** @var list<array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}> $hits */
        $hits = array_slice($fused['hits'], ($page - 1) * $per_page, $per_page);
        $meta = ['variants' => []];

        foreach ($variant_lists as $index => $list) {
            $meta['variants'][] = [
                'query' => $list['variant']->query,
                'source' => $list['variant']->source,
                'hits' => count($list['hits']),
                'admitted' => $fused['admitted'][$index] ?? 0,
            ];
        }

        if ($anchor_scores === null) {
            $meta['variants_skipped'] = 'unanchored';
        }

        return [
            new AdvancedSearchResult($hits, $total, $page, $per_page, (int) ceil($total / max(1, $per_page)), $original->meta),
            $meta,
        ];
    }

    /**
     * How many distinct documents the head can hold: those of the original's head and of the variant lists.
     *
     * @param  list<array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}>  $head_original
     * @param  list<array{variant: QueryVariant, hits: list<array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}>}>  $variant_lists
     */
    private function documentCount(array $head_original, array $variant_lists): int
    {
        $ids = [];

        foreach ([$head_original, ...array_map(static fn (array $list): array => $list['hits'], $variant_lists)] as $hits) {
            foreach ($hits as $hit) {
                $ids[(string) $hit['id']] = true;
            }
        }

        return count($ids);
    }

    /**
     * Whether an anchor scorer is available, asked with no hit before any variant runs: null (or a throw, logged)
     * means none, and then no variant runs.
     */
    private function anchorScorerAvailable(Model $model, string $query): bool
    {
        try {
            return $this->app->make(IVariantAnchorScorer::class)->score($model, $query, []) !== null;
        } catch (Throwable $exception) {
            Log::warning('The variant anchor scorer failed; searching without variants', ['error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * The anchor scores of the hits found only by variants (not among `$head_original`), added to `$known`: only
     * the hits not scored yet are sent, and no call is made when there is none. Null when the scorer answers null
     * or throws (logged), and from then on for the rest of the search.
     *
     * @param  list<array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}>  $head_original
     * @param  list<array{variant: QueryVariant, hits: list<array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}>}>  $variant_lists
     * @param  array<string, float>|null  $known
     * @return array<string, float>|null
     */
    private function anchorScores(Model $model, string $query, array $head_original, array $variant_lists, ?array $known): ?array
    {
        if ($known === null) {
            return null;
        }

        $in_original = array_flip(array_map(static fn (array $hit): string => (string) $hit['id'], $head_original));
        $pending = [];

        foreach ($variant_lists as $list) {
            foreach ($list['hits'] as $hit) {
                $id = (string) $hit['id'];

                if (! isset($in_original[$id]) && ! isset($known[$id]) && ! isset($pending[$id])) {
                    $pending[$id] = $hit;
                }
            }
        }

        if ($pending === []) {
            return $known;
        }

        try {
            $scores = $this->app->make(IVariantAnchorScorer::class)->score($model, $query, array_values($pending));
        } catch (Throwable $exception) {
            Log::warning('The variant anchor scorer failed; keeping the variant-only hits out', ['error' => $exception->getMessage()]);
            $scores = null;
        }

        if ($scores === null) {
            $this->app->make(SearchDegradations::class)->note(SearchDegradations::VARIANTS_UNANCHORED);

            return null;
        }

        return array_replace($known, $scores);
    }

    /**
     * The date filter of the query, or null when there is none to apply: the model declares no date field, the
     * request already filters on it (dates passed explicitly win over dates read from the text), or the query
     * names no date. The interval comes from the intent, else from the plan; a recency request uses the
     * windows of the plan (`filters.recency_windows_days`), else the configured ones. A failure here costs the
     * date filter, never the search.
     *
     * @param  array<string, mixed>  $intent
     * @param  array<string, mixed>  $plan
     */
    private function dateFilterFor(Model $model, array $intent, array $plan, ?FiltersGroup $filters, int $per_page): ?QueryDateFilter
    {
        try {
            $field = method_exists($model, 'searchDateField') ? $model->searchDateField() : null;

            if (! is_string($field) || $field === '' || $this->filtersOn($filters, $model, $field)) {
                return null;
            }

            $plan_filters = $this->planSection($plan, 'filters');
            $windows = $this->recencyWindows($plan_filters['recency_windows_days'] ?? null);

            foreach ([$intent['date_range'] ?? null, $plan_filters['date_range'] ?? null] as $range) {
                $date_filter = is_array($range) ? QueryDateFilter::forInterval($field, $range['from'] ?? null, $range['to'] ?? null, $windows) : null;

                if ($date_filter instanceof QueryDateFilter) {
                    return $date_filter;
                }
            }

            if (($intent['recent'] ?? false) !== true && ($plan_filters['recent'] ?? false) !== true) {
                return null;
            }

            $minimum = config('core.search.recency_min_results', 3);

            return QueryDateFilter::forRecency($field, CarbonImmutable::today(), $windows, min($per_page, is_numeric($minimum) ? (int) $minimum : 3));
        } catch (Throwable $exception) {
            Log::warning('Reading the dates of the query failed; searching without a date filter', ['error' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Whether the request filters hold a condition on the field, at any depth.
     */
    private function filtersOn(?FiltersGroup $filters, Model $model, string $field): bool
    {
        if (! $filters instanceof FiltersGroup) {
            return false;
        }

        foreach ($filters->filters as $node) {
            if ($node instanceof FiltersGroup && $this->filtersOn($node, $model, $field)) {
                return true;
            }

            if ($node instanceof Filter && in_array($node->property, [$field, $model->getTable() . '.' . $field], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The windows of the plan when it carries a list, else the configured ones.
     *
     * @return list<int>
     */
    private function recencyWindows(mixed $planned): array
    {
        if (! is_array($planned)) {
            return $this->dateResolver()->recencyWindows();
        }

        return array_values(array_filter(
            array_map(static fn (mixed $days): int => is_numeric($days) ? (int) $days : 0, $planned),
            static fn (int $days): bool => $days > 0,
        ));
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function withMeta(AdvancedSearchResult $result, array $meta): AdvancedSearchResult
    {
        return new AdvancedSearchResult(
            hits: $result->hits,
            total: $result->total,
            page: $result->page,
            perPage: $result->perPage,
            totalPages: $result->totalPages,
            meta: [...$result->meta, ...$meta],
        );
    }

    private function dateResolver(): DateExpressionResolver
    {
        return $this->dates ?? $this->app->make(DateExpressionResolver::class);
    }

    /**
     * Runs one stage of the search, timed only when timings were asked for. A stage that throws is rethrown
     * unchanged; the durations measured up to that point are logged, since no result will carry them.
     *
     * @template TResult
     *
     * @param  SearchStageTimings::INTENT|SearchStageTimings::PLAN|SearchStageTimings::VECTOR|SearchStageTimings::ENSEMBLE  $stage
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    private function stage(?SearchStageTimings $timings, string $stage, Closure $callback): mixed
    {
        if (! $timings instanceof SearchStageTimings) {
            return $callback();
        }

        try {
            return $timings->measure($stage, $callback);
        } catch (Throwable $exception) {
            Log::info('Search stage failed; timings measured so far', [
                'failed_stage' => $stage,
                'timings' => $timings->toMeta(),
                'error' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    /**
     * Asks the guard only when the plan wants vectors, so a keyword-only search never reports a reason.
     *
     * @param  array<string, mixed>  $plan
     */
    private function vectorAvailability(Model $model, array $plan, SearchStrategy $strategy): VectorAvailability
    {
        $retrieval = $this->planSection($plan, 'retrieval');

        if (($retrieval['use_vector'] ?? false) !== true || ! $strategy->embedder instanceof ITextEmbedder) {
            return VectorAvailability::yes();
        }

        $guard = $this->vector_availability ?? $this->app->make(IVectorSearchAvailability::class);

        return $guard->check($model);
    }

    private function tuningProfile(): RetrievalTuningProfile
    {
        return $this->tuning ?? $this->app->make(RetrievalTuningProfile::class);
    }

    private function engineFor(Model $model): ?ISearchEngine
    {
        if (! method_exists($model, 'searchableUsing')) {
            return null;
        }

        $engine = $model->searchableUsing();

        return $engine instanceof ISearchEngine ? $engine : null;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function applyEngineCapabilities(ISearchEngine $engine, array $plan): array
    {
        $retrieval = $this->planSection($plan, 'retrieval');

        if (($retrieval['use_vector'] ?? false) !== true) {
            return $plan;
        }

        if ($engine->supportsOrchestratedVectorSearch()) {
            return $plan;
        }

        $plan['retrieval'] = $retrieval;
        $plan['retrieval']['use_vector'] = false;
        $plan['retrieval']['use_ensemble'] = false;

        $plan['ensemble'] = $this->planSection($plan, 'ensemble');
        $plan['ensemble']['keyword_weight'] = 1.0;
        $plan['ensemble']['vector_weight'] = 0.0;
        $plan['ensemble']['hybrid_weight'] = 0.0;

        $plan['vector'] = $this->planSection($plan, 'vector');
        $plan['vector']['enabled'] = false;

        return $plan;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function planSection(array $plan, string $key): array
    {
        $section = $plan[$key] ?? [];

        return is_array($section) ? $section : [];
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<float>|null
     */
    private function resolveVector(string $query, array $plan, SearchStrategy $strategy, ?SearchStageTimings $timings): ?array
    {
        $retrieval = is_array($plan['retrieval'] ?? null) ? $plan['retrieval'] : [];
        $embedder = $strategy->embedder;

        if (($retrieval['use_vector'] ?? false) !== true || ! $embedder instanceof ITextEmbedder) {
            return null;
        }

        try {
            return $this->stage($timings, SearchStageTimings::VECTOR, static fn (): array => $embedder->embed($query));
        } catch (Throwable $exception) {
            // A search never errors because a model was unavailable: keep the keyword results.
            Log::warning('Query embedding failed; searching without the vector', ['error' => $exception->getMessage()]);
            $this->app->make(SearchDegradations::class)->note(SearchDegradations::EMBEDDER_FAILED);

            return null;
        }
    }

    private function strategyFor(SearchMode $mode, ?string $withheld_reason): SearchStrategy
    {
        if ($withheld_reason === null || $mode === SearchMode::Fast) {
            return $this->strategies->resolve($mode);
        }

        $cheap = $this->strategies->resolve(SearchMode::Fast);

        return new SearchStrategy(
            applied_mode: $cheap->applied_mode,
            planner: $cheap->planner,
            reranker: $cheap->reranker,
            intent_parser: $cheap->intent_parser,
            embedder: $cheap->embedder,
            max_retries: $cheap->max_retries,
            degraded_reason: $withheld_reason,
        );
    }

    /**
     * The plan of a retry: the first one found too little, so cast a wider net. The candidate window doubles
     * (up to 200), the intent expansion is dropped by the caller, which searches the user's own words, and
     * semantic retrieval is switched on when the strategy has an embedder and a vector profile is available.
     *
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function relaxedPlan(array $plan, int $per_page, SearchStrategy $strategy): array
    {
        $retrieval = $this->planSection($plan, 'retrieval');
        $retrieval['use_fulltext'] = true;
        $size = $retrieval['size'] ?? null;
        $retrieval['size'] = min(200, max($per_page, is_numeric($size) ? (int) $size : $per_page) * 2);

        if ($strategy->embedder instanceof ITextEmbedder && VectorProfileContext::get() instanceof VectorProfile) {
            $retrieval['use_vector'] = true;
            $retrieval['use_ensemble'] = true;
            $plan['ensemble'] = [...$this->planSection($plan, 'ensemble'), 'keyword_weight' => 0.35, 'vector_weight' => 0.35, 'hybrid_weight' => 0.30];
            $plan['vector'] = [...$this->planSection($plan, 'vector'), 'enabled' => true];
        }

        $plan['retrieval'] = $retrieval;

        return $plan;
    }

    /**
     * @return array{mode_requested: string, mode_applied: string, degraded_reason: string|null, retries_used: int}
     */
    private function searchMeta(SearchMode $requested, SearchStrategy $strategy, int $retries_used = 0, ?string $noted = null): array
    {
        return [
            'mode_requested' => $requested->value,
            'mode_applied' => $strategy->applied_mode->value,
            'degraded_reason' => $strategy->degraded_reason ?? $noted,
            'retries_used' => $retries_used,
        ];
    }

    /**
     * @param  array<string, mixed>  $intent
     */
    private function expandedQuery(array $intent, string $fallback): string
    {
        $query = $intent['query'] ?? null;

        if (! is_array($query)) {
            return $fallback;
        }

        $expanded = $query['expanded'] ?? null;

        return is_string($expanded) && $expanded !== '' ? $expanded : $fallback;
    }
}
