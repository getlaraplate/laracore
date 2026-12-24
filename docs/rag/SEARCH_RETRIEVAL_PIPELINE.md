# Search retrieval pipeline — developer and operator guide

How an orchestrated search request becomes a ranked list. Adaptive text matching (fuzziness,
required terms, engine translation) is a separate concern documented in
[SEARCH_MATCHING_DEVELOPER.md](./SEARCH_MATCHING_DEVELOPER.md) and
[SEARCH_MATCHING_USER.md](./SEARCH_MATCHING_USER.md).

## Entry point and mode

`CrudService::search()` picks the path from `SearchRequestData->mode` (`mode` query parameter,
default `auto`):

| `mode` | Path |
|--------|------|
| `orchestrated` | always `AdvancedSearchService` |
| `auto` (default) | `AdvancedSearchService` when `available()` (engine implements `ISearchEngine` **and** `supportsOrchestratedSearch()`), otherwise plain Scout |
| `basic` | always plain Scout, no orchestration |

An engine that does not support orchestration returns `AdvancedSearchResult::empty()` with
`meta['unsupported_driver'] = true` when `orchestrated` was forced.

## Search modes: how much a request spends

`AdvancedSearchService::search()` takes a `SearchMode` (`$mode`, default `fast`) and asks one contract,
`ISearchStrategyResolver`, for the components of this request. The resolver returns a `SearchStrategy`: planner,
reranker, intent parser, an optional embedder and a retry cap. The service holds no planner, reranker or
embedder of its own, so the cost of a search is decided per call, never at boot.

| Mode | What it runs | Cost |
|------|--------------|------|
| `fast` (default) | Core's `FallbackSearchPlanner`, `HeuristicReranker`, `SimpleQueryIntentParser`; no query vector | milliseconds, no external call |
| `balanced` | the same, plus the query embedding (the AI module's `SearchEmbedder`), so lexical and vector retrieval are fused | one embedding call, about 80 ms once the model is warm |
| `deep` | LLM intent parsing and planning, cross-encoder reranking when the plan asks for it, the embedding, and up to two retries | seconds per LLM call, real money on a paid provider |

Core binds `CoreSearchStrategyResolver`, which ignores the mode and always returns the `fast` set: Core has
no embedder and no LLM. A module that can do more rebinds `ISearchStrategyResolver` (the AI module binds
`AiSearchStrategyResolver`); Core never names it. `Balanced` and `Deep` are therefore served as `fast` when no
module offers them.

**Degradation is part of the contract.** A search never fails because a model is unavailable. Whatever prevents
the requested mode produces the cheaper result and says why, in `meta['search']['degraded_reason']`:

| `degraded_reason` | Cause |
|-------------------|-------|
| `mode_unavailable` | no installed module offers the requested mode (Core's resolver) |
| `search_orchestration_disabled` | the AI overlay is switched off by the Setting `features.search_orchestration.enabled` of the AI module (Filament, Settings) |
| `embedder_unavailable` | the embedding service could not be built |
| `deep_unavailable` | the LLM components could not be built |
| `rate_limited` | the person started more deep searches than `search.deep_per_minute` allows |

A failure during the search is handled where it happens, and the component that falls back notes it in
`SearchDegradations` (a scoped object, emptied at the start of every search); the first note becomes
`degraded_reason` when the strategy itself did not degrade:

| `degraded_reason` | Fallback inside the search |
|-------------------|----------------------------|
| `llm_unavailable` | the LLM intent parser or planner failed or timed out and the search used its rules; also set when a repeated query is served a cached rule-based plan |
| `embedder_failed` | the query embedding threw (logged) and the search ran on keywords |
| `reranker_failed` | the reranker threw (logged) and the fused order was kept, with `reranked=false` |
| `variant_failed` | the search of a query variant threw (logged) and counted as an empty list, see [Query variants](#query-variants) |
| `variants_unanchored` | no anchor scorer was available, so no query variant ran, or the scorer could not rate the variant-only hits and the original result was returned unfused |

`mode_applied` still says what the strategy was (`deep`), so a client sees both: it got `deep`, and part of it
fell back. A client should read `degraded_reason` as well as `mode_applied` rather than assume it got the mode it
asked for.

**Retries.** `$retries` is how many times the caller lets a poor result be searched again, capped by the strategy
(`max_retries`: 0 for `fast` and `balanced`, 2 for `deep`). `SearchQualityEvaluator` judges the result (fewer than five
hits, fewer than three distinct ones, or an average score under the plan's `retry_policy` threshold). A retry
is not the same query again: the candidate window doubles up to 200, the user's own words replace the intent
expansion, and vector retrieval is switched on when the strategy has an embedder. The retry replaces the first
result only if it has at least as many hits. `meta['search']['retries_used']` reports how many ran.

**On the wire.** The search endpoint takes two parameters for this, next to the existing `mode`
(`auto|basic|orchestrated`, which picks the *path* and is unrelated to cost):

| Parameter | Values | Default | Effect |
|-----------|--------|---------|--------|
| `cost` | `fast`, `balanced`, `deep` | `fast` | the search mode above; an unknown value reads as `fast`, never an error |
| `retry` | integer 0 or more | `0` | retries the caller allows after a poor result; clamped to the setting `search.max_retries` (default 2), then to the strategy's cap |

`cost` matters only on the orchestrated path; a plain Scout search ignores it. (It is not the `depth` of the graph search.) The response carries
`meta.search` (`mode_requested`, `mode_applied`, `degraded_reason`, `retries_used`); it is the only part of the engine meta the HTTP
response serializes. `deep` has no permission of its own. It is limited per person by the setting
`search.deep_per_minute` (default 6, counted per signed-in user, else per IP address); over the limit the
search is served as `fast` with `degraded_reason: rate_limited` and a 200, not refused. Both settings are in the
`search` group and change without a deploy.

## The five steps

```text
AdvancedSearchService::search()
  1. IQueryIntentParser::parse()        -> optional query expansion, date_range and recent
  2. ISearchPlanner::safePlan()         -> the plan (which strategies, weights, rerank)
     applyEngineCapabilities()          -> plan downgraded to keyword if engine lacks kNN
     TextMatchOptionsResolver::resolve() -> ResolvedTextMatch (lexical only, carries the query analysis)
     RetrievalTuningProfile::apply()    -> measured profile per QueryClass, only when search.adaptive_tuning is on
  3. resolveVector()                    -> query embedding of the full question, or null
  4. dateFilterFor() / searchWithDates() -> date interval as a filter, widened when it finds too little
     SearchQueryAnalyzer::withoutRequestWords() -> keyword query without request words
     EnsembleSearchService::search()
       executeScoutSearch() x1 or x3    -> keyword | vector | hybrid, SEQUENTIAL
       RankFusion::fuse()               -> weighted normalized score + RRF + agreement
  5. rerankTopK()                       -> IReranker over the fused top-K
  6. variantLists() / VariantFusion::fuse() -> only when query variants run: see Query variants
```

### Step 2 — the plan decides how many strategies run

`FallbackSearchPlanner::fallbackPlan()` (Core, no LLM) applies two rules:

```php
$is_short   = mb_strlen($query) < 20;
$has_numbers = (bool) preg_match('/\d/', $query);
$use_vector  = VectorProfileContext::get() instanceof VectorProfile && ! $has_numbers;
```

| Condition | Strategies executed |
|-----------|---------------------|
| no vector profile (`IVectorProfileProvider::current()` returns `null`) | `keyword` only |
| query contains any digit | `keyword` only |
| engine without `supportsOrchestratedVectorSearch()` | `keyword` only (plan downgraded by `applyEngineCapabilities()`) |
| the strategy has no embedder (`fast`, or the AI module absent or its overlay disabled) | `keyword` only (`$vector === null`) |
| otherwise | `keyword` + `vector` + `hybrid` |

**One or three, never two**: `hybrid` runs only when both `use_fulltext` and `use_vector` are true.
The three Scout calls are **sequential**, not parallel. When a strategy does not run, its weight is
removed and the remaining weights are renormalized to sum to 1.0
(`RankFusion::renormalizeWeights()`), so a keyword-only run gives keyword weight 1.0 and
fusion becomes a pass-through.

`SearchOrchestratorAgent` (AI module) can replace the planner with an LLM-produced plan; it is
clamped and validated before use, and falls back to the same rule-based plan on any failure.

### Step 2b — the retrieval tuning profile (L1)

When the `search.adaptive_tuning` runtime setting (`core.search.adaptive_tuning`, group `search`,
seeded **off**) is on, `RetrievalTuningProfile::apply()` merges a committed parameter set into the
plan right after the planner and the capability downgrade, so it covers both planners. It is not
learning: nothing reads user behaviour and two identical requests get identical plans.

The query class comes from the analysis `TextMatchOptionsResolver` already made (no second
tokenizer), via `QueryClass::fromAnalysis()`, in this precedence:

| Class | Condition |
|-------|-----------|
| `identifier` | a significant numeric, UUID, email or structured-identifier token (`INV-1042`) |
| `short_keyword` | at most two significant tokens |
| `multi_term` | three to five significant tokens and fewer than two stopwords |
| `natural_language` | anything longer, or two stopwords or more |

Short words and acronyms are protected from fuzziness by text matching but are not codes, so they
do not make a query an `identifier`.

The profile is `Modules/Core/config/search_tuning.php` (`config('search_tuning')`): a `version`, a
`default` set and one optional set per class. The class set overrides `default`; a parameter left
out keeps the planner value. Allowed parameters: `keyword_weight`, `vector_weight`,
`hybrid_weight`, `rrf_weight`, `agreement_boost`, `rerank_blend` (numbers in `[0, 1]`), `rrf_k` and
`rerank_top_k` (integers >= 1); a set defining all three weights must keep one positive. The
profile only writes `plan.ensemble` and `plan.ranking`; it never touches `plan.retrieval`, so
whether vector search runs stays a capability question.

With the switch off, or a missing or invalid profile, the plan is returned untouched (an invalid
profile logs one warning per process). The shipped profile restates the L0 constants
(`rrf_k` 60, `rrf_weight` 0.25, `agreement_boost` 0.15, empty class sets), so switching it on
changes only `meta['tuning']` until a measured profile is committed. A profile with measured values
must cite its source in a `report` key, a path relative to the Core module under
`docs/evaluations/retrieval-tuning/`: a report of `test:ai:tune-retrieval` that passed the held-out
validation and the noise check and holds the same `default` and class sets (checked by
`CommittedRetrievalTuningProfileTest`; the runtime ignores the key). Profile values come from
`test:ai:tune-retrieval` (AI module), never from intuition: see
`Modules/AI/docs/rag/MODULE.md`. The tuner holds out a share of its cases to validate the winner and
withholds class overrides backed by too few cases, and it declares no winner when the gain over the committed profile is no bigger than what one flipped case of its sample could produce (the noise margin), so a profile is not just the best fit to its dataset.

### Step 2c: dates in the query

A query that names a date can narrow the search to it. The filter applies only to a model that declares
which of its columns holds the date, so a model without the declaration is unaffected.

**The declaration.** The model sets `protected ?string $searchDateField = 'valid_from';`. `Searchable::searchDateField()`
reads it through `property_exists()` (like `$embed`; the trait does not declare the property) and returns `null`
for a model without it, or with an empty value. The column must be one the engine can filter on. If the engine refuses the filter, the search runs without the date
(logged as a warning), never as an error.

**Reading the dates.** `DateExpressionResolver` (rules, no model call) holds one pattern table per language, `en` and
`it`. The table of the requested locale (`LocaleContext`) is tried first, then the other; a locale with no table
tries every table. It recognises:

| Kind | English examples | Italian examples |
|------|------------------|------------------|
| year, after a preposition | "of 2024", "in 2024", "during the year 2024" | "del 2024", "nel 2024", "dell'anno 2024" |
| month and year | "March 2025", "in March of 2025" | "marzo 2025", "dicembre del 2023" |
| previous month | "last month", "previous month" | "il mese scorso", "lo scorso mese" |
| previous year | "last year", "previous year" | "l'anno scorso", "lo scorso anno" |
| recency | "recent", "latest", "newest", "most recent" | "recenti", "ultimi", "ultime", "i più recenti" |

Years run from 1900 to 2199. A year alone needs a preposition before it, so a bare number ("iphone 2024") is not a
year; a month needs its year and is not read without it. Both apostrophes (`'` and `’`) are accepted. The result is an inclusive interval
(`from`, `to` as `YYYY-MM-DD`), which the intent parser returns as `date_range` (`SimpleQueryIntentParser`) together
with a `recent` flag; `FallbackSearchPlanner` carries them in `plan.filters` (`date_range`, `recent`,
`recency_windows_days`). The AI module's LLM intent parser keeps the same rules first and uses the interval of the
model only when the rules read none (see `Modules/AI/docs/rag/MODULE.md`).

**Choosing the source** (`AdvancedSearchService::dateFilterFor()`), first match wins:

1. The model declares no date field: no filter.
2. The request's own filters already hold a condition on that field (`field` or `table.field`, at any depth of the
   group): no filter. A date passed explicitly in the request wins over a date read from the text.
3. The `date_range` of the intent, else the one of the plan. Only valid `YYYY-MM-DD` sides count, and one side may be
   open.
4. A recency request (`recent` in the intent or the plan): the last N days up to today, for each window N.

Reading the dates never costs the search: any failure there is logged and the search runs without a date filter.

**Widening.** A date read from the text must not empty a result by itself, so `searchWithDates()` runs the ensemble
under a list of intervals and stops at the first one that finds enough, then falls through to one run with no date
filter and the original keyword query:

| Request | Intervals tried, in order | Stops when |
|---------|---------------------------|------------|
| a named interval | the interval as read; then it widened on both sides by each window (`[from - N, to + N]`); then no filter | the run has at least one hit |
| recency | `[today - N, today]` for each window N; then no filter | the run has at least `min(perPage, core.search.recency_min_results)` hits |

"Hits" is `AdvancedSearchResult::total`, not the page, so every page of a search picks the same window. Each interval
reaches the engine as two column filters, `>= from` and `< the day after to` (a date-time on the last day is inside),
AND-ed with the request filters, which stay untouched. They go through the same advanced-filters path for every engine
(a `range` clause on Elasticsearch, a query callback on the database engine, a range on the `int64` timestamp of the
date on Typesense, see `MODULE.md`, "Search abstractions and engines"); on Typesense it was checked on the filter string
the engine writes, not on a live cluster. On the dated attempts the date words are taken out of the keyword query
(`DateExpressionResolver::withoutDateExpressions()`), otherwise "reports of 2024" would require the term "2024" in the
text; when nothing else would be left the full keyword query is kept. The final run with no filter keeps the date
words. The vector branch always embeds the full question.

| Key | Default | Meaning |
|-----|---------|---------|
| `core.search.recency_windows_days` | `[90, 365]` | the windows, in days, in the order they are tried; an entry that is not a positive whole number is dropped, no valid entry gives the default |
| `core.search.recency_min_results` | `3` | hits a recency window needs before the search stops widening |

Both are code defaults read with `config()`; no setting row is seeded. A plan can carry its own list
(`filters.recency_windows_days`), which wins over the configuration.

**`meta['date_filter']`** is present only when a date filter was considered:

```php
['field' => 'valid_from', 'source' => 'query'|'recent', 'from' => '2024-01-01'|null, 'to' => '2024-12-31'|null,
 'widened' => 0, 'applied' => true]
```

`from` and `to` are the interval that gave the result, `widened` is how many widenings it took (0 is the interval as
read). When the search ended without a date filter, `applied` is `false`, `from` and `to` are `null`, `widened` is the
number of intervals tried, and `reason` is `field_not_filterable` if the engine refused the filter.

### Step 2d: request words in the keyword query

A reader types how they ask ("find me", "articoli su") as well as what they want. `core.search.request_words` is a map
from language to a list of words or phrases (English and Italian ship). `SearchQueryAnalyzer::withoutRequestWords()`
removes them from the **keyword** query only:

- The list of the locale's language applies (`it_IT` reads `it`), no other; a language without a list removes nothing.
- A word or phrase matches whole, case-insensitively, with or without the accents of its vowels, and with either
  apostrophe ("c'e" matches "c'è"). Longer phrases go first.
- The query is never emptied: when only request words and stopwords would be left (judged by `analyze()`), the query is
  returned unchanged.
- The vector branch embeds the full question; the request words carry meaning for an embedding.
- The query class that picks the tuning profile is still read from the full query. The terms sent to the keyword and
  hybrid branches, the text-match options resolved for them, and the query the reranker receives are the ones without
  the request words.

Extend the list in `Modules/Core/config/config.php` (`search.request_words`) to add a language or a phrase. It is
configuration, not a runtime setting.

### Step 3 — the query vector is an AI-module capability

```php
if (($retrieval['use_vector'] ?? false) !== true || ! $embedder instanceof ITextEmbedder) {
    return null;
}
```

The embedder comes from the `SearchStrategy`, not from the container. Core's strategy has none, so a `fast`
search is keyword-only; the AI module's resolver supplies `SearchEmbedder` for `balanced` and `deep`. Without the AI
module the query vector is `null` and the pipeline stays keyword-only. This is independent of
the vector profile: both must hold. An embedder that throws is logged (`Query embedding failed`) and
the search continues on keywords.

What is lost without the AI module, per contract:

| Contract | Core fallback | Effect when AI is absent |
|----------|---------------|--------------------------|
| `ITextEmbedder` | none | vector and hybrid retrieval unavailable (`fast` only) |
| `IReranker` | `HeuristicReranker` (pure PHP lexical scoring) | reranking still runs, coarser |
| `ISearchPlanner` | `FallbackSearchPlanner` (rules above) | plans by rules instead of LLM |
| `IQueryIntentParser` | `SimpleQueryIntentParser` | basic intent, no LLM expansion |

Only the embedder has no Core fallback. Lexical tokenization is not affected: it belongs to the
engine analyzers and to `TextMatchOptionsResolver`, both in Core.

### Vector availability guard

Before the query is embedded, `AdvancedSearchService` asks `IVectorSearchAvailability::check($model)`
whether vectors may be used. It asks only when the plan wants vectors and `ITextEmbedder` is bound,
so a keyword-only search never reports a reason. When the answer is no, the query vector is `null`,
the search runs keyword-only (no engine error), and the result carries `meta['vector_disabled']`
with the reason. Core defines the profile contract and has no vector setting: vector search is available
only when a module binds an `IVectorProfileProvider` that returns a `VectorProfile` (the AI module does);
Core's default binding, `NullVectorProfileProvider`, returns `null`. Core's `VectorSearchAvailability` answers
`disabled`, `dimension_mismatch` or `yes`, and modules decorate it to add reasons. Reasons, checked in this order:

| Reason | Cause | Checked by |
|--------|-------|------------|
| `disabled` | there is no vector profile: `IVectorProfileProvider::current()` returns `null` (no module provides one, or the AI module's embeddings feature is off) | Core `VectorSearchAvailability` |
| `dimension_mismatch` | the engine's index maps vectors of another length than the profile's `dimensions` | Core `VectorSearchAvailability`, for engines implementing `IReportsVectorDimensions` (Elasticsearch: `embeddings.properties.vector.dims` of the model's index), cached 60 s per model class |
| `suspended` | an embedding model switch is running, or failed after its start (`EmbeddingSwitchStore::isSwitching()`, derived from the state in `features.embeddings.switch`; a failure in the `preflight` phase does not suspend) | AI `EmbeddingVectorSearchAvailability`, which decorates Core's guard |
| `no_vectors` | no `core_model_embeddings` row carries the active profile's `model_key` | AI `EmbeddingVectorSearchAvailability` |
| `yes` | none of the above | |

Without the AI module only `disabled`, `dimension_mismatch` and `yes` exist. With it, `suspended` and
`no_vectors` are added, and `no_vectors` also answers when nothing has been embedded yet. The AI model switch calls
`VectorSearchAvailability::forget()` at activation, so the new dimensions are read at once instead
of after the cache expires. Engines that do not report dimensions (database, Typesense) skip the
`dimension_mismatch` check.

Index documents carry the vectors of one model only: `Searchable::toSearchableArray()` keeps the
embedding rows whose `model_key` equals `VectorProfileContext::modelKey()`, which is the key of the
`IVectorProfileProvider::current()` profile unless code runs inside `VectorProfileContext::using($profile, ...)`
(the switch does, to write documents with the target's vectors; the override replaces the whole profile: key,
dimensions, similarity and floor). With no profile `toSearchableArray()` emits no `embeddings` at all and no vector
field is indexed: the document is keyword-only.

### The similarity floor

A `VectorProfile` may carry `minSimilarity`, the lowest similarity a vector hit needs to count. It belongs to the
profile, not to a setting, because score scales change with the model and a floor left over from another model cuts
silently. Null (the default) means no floor.

**Scale.** The floor is on the scale of the similarity function itself: the cosine for `cosine`, the dot product of
unit vectors for `dot_product`. It is not the engine score: Elasticsearch reports `(1 + cosine) / 2` for a cosine hit,
so a cosine of 0.6 scores 0.8. It is not the scale of the AI module's documentation threshold either
(`ai.features.faq.min_similarity`), which is applied to the score the documentation store returns.

**`VectorProfile::similarityFloor()`** is what the engines read: `minSimilarity` for a `cosine` or `dot_product`
profile, `null` for any other (`l2_norm` is a distance, so a minimum similarity there would be a maximum distance).

| Engine | What the floor does |
|--------|---------------------|
| Elasticsearch | sent as `similarity` in the kNN clause (`cosine` and `dot_product` profiles); with no floor the clause is unchanged |
| Database, PostgreSQL with pgvector | `cosine` profile only (the only similarity the pgvector path supports): the predicate `distance <= 1 - floor` on the cosine distance; with no floor there is no cut |
| Database, MySQL and SQLite | `cosine` profile only: the match needs a cosine `>= floor`. With no floor, or with another similarity, the built-in cut stays: a cosine above 0.7 |
| Typesense | not read |

On MySQL and SQLite the floor replaces the built-in 0.7 cut, it is not combined with it. A floor below 0.7 therefore
returns rows the fixed cut used to drop; a floor above it is stricter. The 0.7 is a constant that does not know the
model, which is the thing a profile floor is for.

**`IReportsVectorSimilarity::vectorSimilarity(float $score, VectorProfile $profile): ?float`** is the inverse of an
engine's score transform: it turns the score of a pure vector hit back into the similarity, so a floor can be measured
on the right scale (`test:ai:tune-retrieval` of the AI module uses it to recommend a value; it never writes one).
Elasticsearch gives `2 * score - 1` for `cosine` and `dot_product`; the database engine gives the score itself on MySQL
and SQLite and `2 - 1 / score` on PostgreSQL, for a `cosine` profile; anything else gives `null`. An engine without the
contract gives no similarity. How a profile sets `min_similarity` and how the recommendation is read:
`Modules/AI/docs/rag/MODULE.md`.

### PostgreSQL with pgvector

On PostgreSQL with the `vector` extension, `core_model_embeddings.embedding` is created as a plain
`vector` column, with no dimension, in its create migration
(`2024_11_05_233754_create_model_embeddings_table.php`; an existing installation needs
`migrate:fresh`, there is no alter migration). Rows of several models, of different lengths, can
coexist. The migration creates no vector index.

Each embedding profile gets its own partial HNSW expression index, built by
`Laraplate\Core\Search\Support\PgvectorProfileIndex` (bound as `IProfileVectorIndex`):

```sql
CREATE INDEX IF NOT EXISTS "me_embedding_<12 hex of sha1(model_key)>" ON "<prefix>core_model_embeddings"
  USING hnsw (("embedding"::vector(N)) <ops>) WHERE ("model_key" = '<model_key>')
```

| `similarity` | Operator class | Distance operator |
|--------------|----------------|-------------------|
| `cosine` | `vector_cosine_ops` | `<=>` |
| `l2` | `vector_l2_ops` | `<->` |
| `ip` | `vector_ip_ops` | `<#>` |

Any other similarity throws `InvalidArgumentException`. The name is a fixed prefix and a hash, so
any key gives a valid identifier. `ensure()` reads `pg_indexes` first and issues the `CREATE INDEX`
only when the name is missing; `ensureOnce()` remembers a key per process. The index is created by
the switch's `indexes` phase and, once per process, by the AI synchronizer before it writes rows of
the active profile; it is dropped with its rows at activation and by `ai:embeddings:prune`.

`DatabaseEngine` searches with the same cast, operator and predicate, so the planner can use the
index: `"embedding"::vector(N) <op> ?::vector`, with N from the profile's `dimensions`, the
operator from its `similarity`, and `"model_key" = '<profile model_key>'` as a
literal (not a binding, so a generic plan still matches the partial predicate). With a profile whose model
key is empty it filters `vector_dims("embedding") = N` instead, because a row of another length would make
the cast fail. With no profile, or a profile with a non-positive dimension, it throws `InvalidArgumentException`
(the first names the missing profile); the availability guard keeps the search from reaching it.

Caveats, none verified on a real PostgreSQL yet (open point of the design spec): the build is not
`CONCURRENTLY`, so it blocks writes to `core_model_embeddings` while it runs; the `pg_indexes` check
ignores `indisvalid`, so an invalid index left by a failed build counts as present; that the planner
uses the partial index for this query is by construction, not measured.

### Step 4 — fusion is weighted score **plus** RRF, not RRF alone

The math lives in `RankFusion` (pure, no engine or container), which `EnsembleSearchService`
delegates to and the offline tuner reuses to re-fuse recorded rankings.

Per strategy, hit scores are min-max normalized to `[0,1]` (`RankFusion::minMaxNormalize()`), because BM25
and cosine similarity are not comparable. Then, for every id seen by at least one strategy:

```text
score = Σ_s (normalized_score_s × weight_s)          // weighted component
      + (Σ_s 1 / (rrf_k + rank_s)) × rrf_weight      // rank-based component
      + agreement_boost × (appearances / strategies) // only when appearances > 1
```

Defaults from the plan: `keyword_weight` 0.35, `vector_weight` 0.35, `hybrid_weight` 0.30,
`rrf_k` 60, `rrf_weight` 0.25, `agreement_boost` 0.15. For short queries the planner shifts weights
to `0.30 / 0.40 / 0.30`.

The rank component makes the fusion robust to scale differences; the weighted component keeps the
within-strategy score distance meaningful; the agreement term rewards ids that more than one
strategy found.

### Step 5 — reranking

Reranking runs on the **fused** list, not on the individual strategy lists, and only on the first
`rerank_top_k` entries (default 30). The reranker receives `{query, text}` pairs, never the raw engine
scores. The text is the one the model provides through `IProvidesRerankerText::rerankerTexts()`, called once
per search with every key to rerank and the language of the search; a model that provides none is read from
the hit source (`buildRerankerText()`: title/name plus body area). This matters when the text is not an
attribute of the model: a search hit carries the model's own columns, and translated text lives elsewhere, so
without the contract a model like the CMS `Content` sent the reranker an empty text for every hit and the
rerank returned the fused order whatever model scored it. When no pair has any text at all the rerank fails
(`meta['reranked'] = false`, a warning in the log) instead of scoring empty pairs.

The blend comes from the plan (`ranking.rerank_blend`, set by the tuning profile when it defines
one), falling back to the `search.reranker.weight` runtime setting (`core.search.reranker.weight`,
seeded `0.6`):

```php
$item['score'] = ($item['score'] * (1 - $blend)) + ($rerank_score * $original_max * $blend);
```

The seeded `0.6` reproduces the historical `0.4 / 0.6` split exactly. `0` keeps the fused order,
`1` ranks the top-K by the reranker alone. `$original_max` rescales the reranker's `[0,1]` output onto the fused score range. A reranker
failure (for example the cross-encoder service being down) is caught, logged as a warning, and the
fused order is returned with `meta['reranked'] = false`. Search never fails because of reranking.
An `IReranker` that cannot score must therefore throw, not answer: `CrossEncoderService` throws on an
error status, an unreachable service and an answer that is not one numeric score per pair, because a
list of invented zeros would pass for a rerank that changed nothing and `meta['reranked']` would say
`true`.

A caller can disable it for one search through the plan (`ranking.use_reranker`); otherwise
`config('core.search.reranker.enabled')` decides, and it is off by default.

## Query variants

A search can run as its original query plus a few **variant queries** (rewordings of it) and fuse the lists
by rank, so a document the user's words miss but a rewording finds can still reach the result. This is a
second fusion level, above the per-strategy fusion of Step 4: `VariantFusion` (pure, no engine or container)
merges whole result lists, one per query.

**Where the variants come from.**

- From the intent: `IQueryIntentParser::parse()` may return `variants`, a list of `{query, source}` (`source`
  is `model`, `expansion` or `caller`). Core's `SimpleQueryIntentParser` proposes none. These run only with the
  setting `search.variants.enabled` on. Then the keyword search uses the user's own query, and an intent
  `expanded` query that differs from it is one more variant with source `expansion` instead of replacing the
  query. With the setting off the expansion keeps its usual role.
- From a caller: `AdvancedSearchService::search(..., variants: [new QueryVariant($query, 'caller')], variantOptions: $options)`.
  A caller's variants run whatever `enabled` says (passing them is the caller's own switch), with
  `$variantOptions`, else the settings.

Either way the list drops empty queries, the query itself and duplicates (compared lowercased with spaces
collapsed) and keeps at most `search.variants.max` (the expansion is the last candidate, so it is the one
dropped when the intent already filled the quota). With no variant left the search is exactly the one without
variants: same engine calls, same meta.

**How they run.**

0. Before any engine call the anchor scorer is probed with the user's query and no hit
   (`IVariantAnchorScorer::score($model, $query, [])`): an available scorer answers `[]`, an unavailable one
   null. On null no variant runs: the search is exactly the one without variants, plus
   `variants_skipped: unanchored`, the `variants_unanchored` degradation and `variants` listing the variants
   considered with `hits` and `admitted` 0.
1. The original runs as usual, but the ensemble is asked for page 1 and `max(depth, page × perPage)` hits
   (`depth` is `search.variants.depth`, 30), so the fusion sees whole lists and the page can be cut from them.
2. Each variant runs once through `EnsembleSearchService`, keyword only: a copy of the original's plan with
   `retrieval.use_vector` and `ranking.use_reranker` off and `retrieval.use_fulltext` on, the request words
   removed, its own text matching, page 1 of `depth` hits, whatever page was asked. It runs under the filters
   the original ran with (the model's default filters, the request filters and the date attempt the original
   applied), never with date attempts of its own.
3. The fusion works at a fixed depth, the same for every page, so every page reads one order: pages never
   repeat a hit or skip one, whichever page is asked first.
   - **Head.** `VariantFusion::fuse()` fuses the first `depth` hits of the original with the variant lists,
     scoring each document `Σ weight / (rrf_k + rank)` over the lists that hold it (`rrf_k` from
     `search.ensemble.rrf_k`, 60). The head holds every document it can admit, not one page's worth.
   - **Tail.** After the head come the rest of the original hits fetched for the page, in the original's own
     order, without the documents the head already holds (`VariantFusion::tail()`). They are original hits only,
     scored `original_weight / (rrf_k + rank)` by their rank in the original.
   - The requested page is cut from head then tail. A page beyond the head is served from the original alone.
   - `total` is the larger of the original total and the length of head plus the tail fetched for the page. It
     is the same on every page while the original has at most `depth` hits; otherwise it can grow, by at most
     the variant-only hits of the head, on the pages deep enough to fetch the end of the original.
4. A poor result is retried as before (`SearchQualityEvaluator` judges the fused hits); a retry reruns the
   original only and fuses it again with the variant lists already fetched.

Variant searches are not timed separately: `meta['timings']['ensemble_ms']` is the original's ensemble, and
`total_ms` includes the variants. They do not go through `SearchCostGuard`.

**Protections.** A rewording drifts from what the user asked, so the fusion is built to let a variant add,
never take over:

- **Original weight.** The original list weighs `original_weight` (1.0), each variant list `variant_weight`
  (0.5). A document of the original list is always kept.
- **Anchoring.** No scorer, no variants. A document found only by variants is kept only when
  `IVariantAnchorScorer` rates it against the user's original query at least `anchor_threshold`. Only the
  variant-only hits of the head are sent (those not among the original's first `depth` hits), once per search,
  so the scorer receives at most `max × depth` hits however deep the page. A document the original ranks below
  `depth` but a variant finds is variant-only for the head: anchored and under the cap it joins the head, else
  it keeps its original place in the tail. The default binding, `NullVariantAnchorScorer`, answers null to the probe, so
  with Core alone no variant runs (step 0). A scorer that answered the probe but answers null (or throws) on
  the real variant-only hits leaves the original result unfused, cut to the page: variants cannot even reorder
  it. Both cases report `meta['search']['variants_skipped'] = 'unanchored'` and note `variants_unanchored`. A
  scorer that throws counts as null.
- **Cap.** The cap is per page: walking the fused order of the head, each page-sized chunk admits at most
  `max(1, floor(per_variant_cap × perPage))` variant-only hits per variant; a hit over its variant's share of
  that page is left out of the head. The tail holds original hits only, so it needs no cap.
- **Failure.** A variant whose search throws is logged, noted `variant_failed` and counts as an empty list; the
  search goes on.
- **Transparency.** Every fused hit carries `score_details.found_by` (the queries that found it, the original
  first) and `score_details.variant_fusion` (`original_rank`, `variant_ranks` per variant query, `anchor`).

**Settings** (runtime, group `search`, config `core.search.variants.*`):

| Setting | Default | Meaning |
|---------|---------|---------|
| `search.variants.enabled` | `false` | run the intent's variants (a caller's variants run regardless) |
| `search.variants.max` | `3` | most variants run beside the original |
| `search.variants.original_weight` | `1.0` | weight of the original list in the fusion |
| `search.variants.variant_weight` | `0.5` | weight of each variant list |
| `search.variants.per_variant_cap` | `0.3` | share of a page that the variant-only hits of one variant may take |
| `search.variants.anchor_threshold` | `0.5` | anchor score a variant-only hit needs, in `[0, 1]` |
| `search.variants.depth` | `30` | hits of the original and of each variant that the fusion sees, the same for every page (at least 1) |

**Meta.** When variants ran, `meta['search']['variants']` lists each one as `{query, source, hits, admitted}`
(`hits`: what its search returned, at most `depth`; `admitted`: the variant-only hits it brought into the head), and
`meta['search']['variants_skipped']` is `unanchored` when the scorer answered null, absent otherwise.

**Rollout.** The feature ships off (`search.variants.enabled` false). Turn it on only after an on/off comparison
on your own queries (the same queries with the setting off and on, comparing the results and the cost), since
each variant is one more engine call per search.

## The language of the results

The query can be in any language and the vectors carry none, so every vector of every document is searched.
What is language-bound is the **result**: it comes back only in the language requested, whether by a
preference or explicitly, which is the language of the `LocaleContext`. A document that has no translation in
that language is not returned, however strongly it matches: an English query that matches an English
translation strongly still brings out the document in Italian when Italian is requested, as long as the
document exists in Italian. This is strict; the `translations.locale_fallback.*` settings govern how a
translated model is shown elsewhere and do not apply to search.

The restriction is part of the engine request, not a clean-up after it. `RequestedLocale::apply()` adds a
`locales` where clause when the model's engine implements `ILocaleFilterableEngine` and its index records
`locales` (`filtersByLocale()`; Elasticsearch does, and a mono-language model such as a ticket does not). Every
search path calls it: `EnsembleSearchService` on every strategy of the orchestrated path, and
`CrudService::searchWithScout()` on the basic one. The basic path used to leave it out, so on Elasticsearch it
returned documents in another language that the orchestrated and auto paths kept out, and matched the text on
the fields of every language. The Elasticsearch engine turns it into a document-level `terms` filter on the nearest-vector search,
on the keyword search and on the text half of a hybrid search, whose hits are added to the vector ones. Applied
only after the top results are fetched, the documents of another language took the first places and were then
dropped, and a request for five results returned one to four. An engine without the capability is left alone:
it would read `locales` as a model attribute and return nothing.

The text half of a hybrid search is added to the nearest-vector hits, so it carries the **same filters as the
vectors**: the language and every filter the caller passed, the ones the keyword and vector strategies already
applied. It used to carry none, so a document that matched the text but not those filters could still come back
through the hybrid strategy. The generic CRUD search passes the user's ACL row filters this way
(`injectAclFilters()`) and used to reload the hits without them, since only `Media` re-authorized on rehydration,
so for those hits the row-level restriction did not hold, on every model but `Media` and whenever vector search
was on (it is off by default). When there is no filter at all the query is unchanged.

The filters in the engine query are no longer the only barrier. `CrudService` reloads the records behind the hits
of both search paths (orchestrated and Scout) through one query that applies the user's ACL row filters to the
database (`AuthorizationService::applyAclFiltersToQuery()`, the same semantics as everywhere else in the CRUD
service) and then the model's own `IAuthorizesSearchRehydration` guard, so a hit the engine should not have
returned (a strategy that dropped the filters, an index out of date) is dropped there. The cost is that such a
hit takes a place in the page. The CMS and SAO application-content providers have always reloaded through an
authorized query.

A model's default search filters reach the engine on every path: the ones it declares
(`ProvidesDefaultSearchFilters`), and, on a host of extenders (`IExtendableModel`, such as CMS `Content`), its type
column `IS NULL`, derived from the host contract (`DefaultSearchFilters::of()`), so the rows extenders own stay out.
The basic path puts them on the Scout builder (`CrudService::searchWithScout()`). `AdvancedSearchService::search()`
joins them to the filters its caller passes, ahead of them (`DefaultSearchFilters::merge()`), so the orchestrated
and auto paths and every direct caller of the service, such as the CMS application-content provider of the in-app
assistant, inherit them. A caller passes only its own filters and never adds the defaults itself. They used to reach
the engine on the basic path only: on the others an extended content that matched the query came back from the
engine, took a place in the page and was dropped on reload by the hiding scope, so the page held fewer records than
asked for. The merged tree gives the Scout builder the same calls in the same order as the basic path, so an explicit
request filter on the same field behaves the same on both: an equality replaces the default on Elasticsearch and
Typesense, which keep one equality per field, and is ANDed with it on the database engine; any other condition is
ANDed with it everywhere. A default field must be filterable in the model's search schema, since the orchestrated
path applies it through the same constraint applier as the request filters. An equality on null is `must_not
exists` on Elasticsearch and the null placeholder on Typesense (see `MODULE.md`, "Search abstractions and engines").

**Extended rows.** Two searches replace the host's exclusion of extended rows, never join it (`$hostRows` of
`DefaultSearchFilters::merge()` and `AdvancedSearchService::search()`), and the constraint applier then removes the
host's hiding scope from the engine's database queries and from the hydration of the hits, so the rows the filters
select survive them (spec `2026-11-17-extended-entity-search-design.md`):

- **An extender** (`/search/shop/products`) runs on the index of its host, kept to its alias, with its own
  permission and ACL (XS1, XS2). `ExtenderFilterTranslator` maps a request filter, an ACL condition and a sort to the
  host index by one rule (XS10): an attribute the extender mounts from its host to the host field of the same name, an
  own column the extender indexes as filterable to `extension.<column>`. A request filter or sort it cannot map
  answers 400; an ACL condition it cannot map is left out of the engine. The hits reload as extenders by their host
  key, under the extender's whole ACL, in the order of the engine.
- **A host opened with `with_extended`** (`/search/cms/contents?with_extended=true`) keeps a plain row, or a row of an
  alias whose table the user may `select` with the part of that extender's ACL the index can apply (XS3 to XS5). The
  reload applies the host ACL to every row and each extender's whole ACL to its rows, then upcasts the extended rows.

| Constraint | Basic | Orchestrated, Auto, direct `AdvancedSearchService` callers |
|---|---|---|
| Default search filters, host exclusion of extended rows | engine (builder `where()`) | engine (merged into the filters) |
| Alias condition of an extender, readable aliases of `with_extended` | engine, in place of the host exclusion; reload | engine, in place of the host exclusion; reload |
| ACL row filters | engine, then reload | engine, then reload |
| Extender ACL (extender search, `with_extended`) | engine for the translatable part, then reload whole | engine for the translatable part, then reload whole |
| Request filters | engine; scopes and relation filters on reload | engine; scopes and relation filters on reload |
| Requested locale (`locales`) | engine, when the engine filters by locale | engine, when the engine filters by locale |

`SearchPathEligibilityContractTest` runs Basic, Orchestrated and Auto on the same rows, filters and user and
requires the same records from each, on a host opened to its extenders and on an extender too. The database engine has no locale field, so `RequestedLocaleSearchPathTest`
covers the locale: on an engine that filters by locale, every path hands it the `locales` restriction, once.

The text is matched on the fields of the requested language only (`title.it`, `subtitle.it`, `content.it`, with
the title boosted), analysed with that language's analyser; fields with no language (`entity`, `preset`, ...)
stay, and nested fields, which a plain `multi_match` cannot reach, dates, numbers and `locales` are left out.
The field list comes from the live mapping of the index (cached for five minutes), because the component fields
are mapped dynamically, as an object with a sub-field per language, and from the model's declared mapping when
the cluster cannot be asked. A caller that names its own fields in the text-match options keeps them. The
consequence for ranking is deliberate: a word that only matches the text of another language no longer counts,
so a request in Italian ranks on Italian text and on the vectors.

## Text fields: stemmed and exact

A text field analysed by a language analyzer is stemmed: "Rossi" and "rosso" share a stem in Italian. So a proper name is
not matched only through its stem, `ElasticsearchTranslator` gives such a field an **exact sub-field**, analysed
without stemming (`standard` analyzer):

```text
title.it          text, analyzer italian          (stemmed)
title.it.exact    text, analyzer standard         (ElasticsearchTranslator::EXACT_SUB_FIELD = 'exact')
```

It applies to the per-locale `locale_properties` objects and to plain `FieldType::Text` fields with a stemming analyzer.
A field analysed by a built-in analyzer that does not stem (`standard`, `simple`, `whitespace`, `keyword`, `stop`,
`pattern`) gets no sub-field, so a slug analysed with `keyword` stays whole.

**Querying.** The text fields of a query come from the live mapping of the index (`ElasticsearchLocaleTextFields`). A
field whose live mapping has `fields.exact` is listed with its exact sibling right after it and with the same boost
(`title.it^2`, `title.it.exact^2`), so the `multi_match` of `buildFreeTextMatchQuery()` queries both. The
`exact_match_boost` phrase clause uses the exact field in place of the stemmed one: a word that only shares the stem of
a name gets no exact boost. A field without a sibling, the wildcard fallback (`title.*^2`, `*`) and fields named by the
caller are unchanged; an index without the sub-field is queried exactly as before.

**Existing indexes.** The sub-field exists only in an index built with it. `MappingStructureComparator::diff()` now
checks the sub-fields (`fields`) that the model declares, and also the keyword sub-field of date fields. A missing one is
reported as `sub-field 'title.it.exact' is declared by the model but missing from the live index; rebuild the index to
analyse the documents into it`, a sub-field of another type with the usual type message. Sub-fields that exist only in
the live index (dynamic `keyword`) are ignored. `scout:check-index` reports every such index as stale until it is
repaired; `scout:sync-mapping` can add the multi-field but the documents already stored are analysed into it only on
reindex. `scout:rebuild` does the whole repair, see [Rebuilding indexes](#rebuilding-indexes-scoutrebuild). Component
fields mapped dynamically (not in the default translation when the mapping was built) get no exact sub-field and are
queried as before.

## Embedding context header

A chunk retrieved alone should still say what it belongs to. A model can declare a one-line header that is put in front
of every chunk of its text before the embedding:

```php
public function embedHeader(?string $locale = null): ?string
{
    return 'Article | ' . $this->title . ' | ' . $this->published_at?->format('Y-m-d');
}
```

`Searchable::embedHeader()` returns `null` by default, so a model that does not override it embeds its text as it is. A
model opts in by overriding it; the method is not part of `IEmbeddableModel`.

- **Per locale.** `$locale` is the locale of the text being embedded; read the translated title of that locale.
- **Embedding input only.** The header is not in the text `prepareDataToEmbedByLocale()` returns, nor in the indexed
  document, nor in the chunk text (which is never stored).
- **Normalised by the AI module.** `ModelEmbeddingSynchronizer::headerFor()` collapses whitespace to one line and cuts
  it at `HEADER_LIMIT` (300 characters); an empty result means no header.
- **Read only what every embedding path has loaded.** The header is part of the content hash, so a header that depends
  on a relation loaded on one path only (the bulk import loads relations, a per-model job reloads the model) would make
  the hash differ between paths and the content would be embedded again each time the other path ran.
- **Hash consequence.** With a header the content hash is `sha256(header . "\0" . text)`; without one it is `sha256(text)`
  as before. A header that appears, changes or goes away re-embeds the locale; unchanged text with the same header is
  skipped. A save of the model, a reindex of the model (its bulk path skips by hash) and the embedding model switch
  re-embed; `ai:embeddings:repair` does not, because it never compares hashes.
- The splitter now runs on the original line structure and the whitespace is collapsed inside each chunk afterwards.
  The consumer side (chunking, hashing, the switch corpus) is documented in `Modules/AI/docs/rag/MODULE.md`.

## Response metadata

`AdvancedSearchResult->meta` carries:

| Key | Meaning |
|-----|---------|
| `driver` | active Scout driver |
| `strategies_executed` / `strategies` | how many and which strategies ran |
| `reranked` | whether reranking actually ran (false after a reranker failure) |
| `reranker_model` | the model that scored the hits, present only when the reranker names it (`IRerankerWithModel`, which `CrossEncoderService` implements from the `model` its service answers with) |
| `matching` | resolved text-match decision plus engine degradations |
| `per_strategy` | per-strategy ordered hits (`id`, `score`, `rank`), consumed by `test:ai:evaluate-retrieval-strategies` and `test:ai:tune-retrieval` |
| `tuning` | present only when the tuning profile was applied: `{applied, profile_version, query_class}` |
| `date_filter` | present only when a date filter was considered: `{field, source, from, to, widened, applied[, reason]}`, see [Step 2c](#step-2c-dates-in-the-query) |
| `search` | always present: `{mode_requested, mode_applied, degraded_reason, retries_used}`, see [Search modes](#search-modes-how-much-a-request-spends); plus `variants` and `variants_skipped` when query variants ran, see [Query variants](#query-variants) |
| `unsupported_driver` | present when the engine cannot orchestrate |
| `vector_disabled` | present when the plan wanted vectors and the guard refused them: `disabled`, `suspended`, `dimension_mismatch` or `no_vectors` |
| `timings` | present only when the `search.debug_timings` setting is on: `{intent_ms, plan_ms, vector_ms, ensemble_ms, total_ms}`, see [Measuring the stages](#measuring-the-stages) |

`AdvancedSearchResult->meta` is what `CrudService` hands to `CrudMeta->search`. The CRUD HTTP response
(`CrudController::buildResponse()`) serializes only its `search` block, as `meta.search`; the other keys are read
in PHP (tests, tinker, the AI evaluation commands), not in the JSON a client receives.

### Measuring the stages

The `search.debug_timings` runtime setting (config `core.search.debug_timings`, seeded off, group
`search`) makes `AdvancedSearchService::search()` time its four costly stages with `hrtime()` and add
`meta['timings']`, in milliseconds rounded to 3 decimals:

| Key | Stage |
|-----|-------|
| `intent_ms` | `IQueryIntentParser::parse()` (an LLM call with the AI overlay, a stopword split without it) |
| `plan_ms` | `ISearchPlanner::safePlan()` only (the AI planner caches a plan per query for 10 minutes) |
| `vector_ms` | resolving `ITextEmbedder` and embedding the query; `null` when no embedding ran (no embedder bound, plan without vectors, or guard refusal) |
| `ensemble_ms` | `EnsembleSearchService::search()`: the 1 or 3 engine calls, fusion and reranking, of the original query only (the searches of [query variants](#query-variants) count in `total_ms`) |
| `total_ms` | the whole `search()` call; the gap to the sum of the four is plan shaping, text-match resolution, tuning and the vector guard |

A stage that did not run is `null`, never `0`. With the setting off nothing is built and the meta is
unchanged. A stage that throws is rethrown unchanged; with the setting on, an `info` log line
`Search stage failed; timings measured so far` carries `failed_stage` and the partial `timings`.

How to take the numbers (a machine that runs the app against its real engine, never the test suite;
`bootstrap/cache/config.php` must not exist where tests run, so do not `config:cache` to switch the
overlay):

1. Pick a searchable model and a representative query. The snippet sets the flag for its own process,
   so the setting row does not need to change; to see timings from a worker instead, set
   `search.debug_timings` to true in Filament > Settings (run `db:seed --class=CoreDatabaseSeeder`
   first if the row is missing).
2. Run, from the laraplate root:

   ```bash
   php artisan tinker --execute '
   config(["core.search.debug_timings" => true]);
   $service = app(Laraplate\Core\Search\Services\AdvancedSearchService::class);
   $model = new Laraplate\CMS\Models\Content();
   $query = "replace with a representative query";
   $metas = [];
   foreach (range(1, 11) as $run) { $metas[] = $service->search($model, $query, 1, 25)->meta; }
   $warm = collect(array_slice($metas, 1))->pluck("timings");
   foreach (["intent_ms", "plan_ms", "vector_ms", "ensemble_ms", "total_ms"] as $stage) {
       $values = $warm->pluck($stage)->reject(fn ($value) => $value === null);
       printf("%-12s cold %10s   warm median %10s\n", $stage, $metas[0]["timings"][$stage] ?? "null", $values->isEmpty() ? "null" : $values->median());
   }
   printf("reranked: %s, vector_disabled: %s\n", var_export($metas[0]["reranked"] ?? null, true), $metas[0]["vector_disabled"] ?? "-");
   '
   ```

   The first run is the cold one (planner cache empty for that query, if it was not searched in the
   last 10 minutes); the median of the other ten is the warm figure. Use a query not searched recently
   to get a true cold run.
3. The loop above measures the path of the `fast` mode, which no longer calls any model. To time the LLM and
   embedding stages, call the AI classes directly with a reachable provider (`OLLAMA_API_URL` for Ollama), for
   example `app(Laraplate\AI\Services\LlmQueryIntentParser::class)->parse($query)`,
   `app(Laraplate\AI\Services\SearchOrchestratorAgent::class)->safePlan($query)` and
   `app(Laraplate\Core\Search\Contracts\ITextEmbedder::class)->embed($query)`, each wrapped in `hrtime()`. Measured
   on 2026-10-09 on a 1 vCPU test server: 23 to 60 s per LLM call, about 80 ms per warm embedding; see the
   *Measurements* section of `2026-09-16-search-modes-and-strategy-resolution-design.md`. The timeout of an LLM
   call in a search is the Setting `features.search_orchestration.timeout` of the AI module (10 s by default, 0 = no limit).
4. Reranking runs only when the plan or the `search.reranker.enabled` setting asks for it: the
   `reranked` line says whether the `ensemble_ms` figure includes it.

`perf:crud` does not exercise this path: it benchmarks `/api/v1/select/{module}/{entity}`, the list
endpoint, without a search query. `test:perf:bench` and `perf:profile` can target
`GET:/api/v1/search/{module}/{entity}?qs=...&mode=orchestrated` for end-to-end latency or a flame
profile (the public API must be exposed, as `perf:crud` does with the `expose_api` setting), but none
of the perf commands prints the response body, so the per-stage split comes from step 2.

## The application search registry

A daily aggregate of what guests and readers search, to find queries that return little or nothing. It is
off by default; the owner approved its privacy review on 2026-12-01, and it is turned on per installation
with `search.registry.enabled`: [search-registry-privacy-review.md](./search-registry-privacy-review.md).

**Who is recorded.** `SearchQueryRecorder` decides on the person, not the route: guests and readers are
recorded; holders of the update permission of the searched model (editors) are not. A search that ended in an
error is not recorded. `CrudController::search()` calls the recorder inside a try/catch that reports and never
fails the search, and the write is queued after the response (`RecordSearchQueryJob`).

**Normalization and exclusions.** `SearchQueryRegistry::normalize()` lowercases the query, collapses
whitespace, strips the request words of the locale (see step 2d) and discards the query (stores nothing) when
it is empty, longer than 255 characters, or holds a token of kind email, UUID, structured identifier or number.

**What a row holds.** One row of `core_search_query_stats` (`SearchQueryStat`) per query, locale, searched
model table and day: `searches`, `low_result_searches` (fewer results than the threshold) and `result_sum`.
Counters are incremented in the database. No user, IP or session is stored.

**Settings** (seeded in `CoreDatabaseSeeder`, edited in Filament, read as `config('core.search.registry.*')`):

| Setting | Default |
|---|---|
| `search.registry.enabled` | `false` |
| `search.registry.retention_days` | `90` |
| `search.registry.low_results_threshold` | `5` |

**Retention.** `php artisan search:prune-registry`, scheduled `->daily()->onOneServer()` beside
`core:prune-media-drafts`, deletes rows whose `day` is older than today minus `retention_days`. It runs also
with the registry off.

## What the `matching` preference does and does not affect

`strict` / `balanced` / `tolerant` / `auto` resolve to granular `TextMatchOptions` and are passed
**only** to the `keyword` and `hybrid` Scout calls. The `vector` call receives no text-match
options: an embedding has no notion of typo tolerance or token coverage.

The preference therefore never changes ensemble weights, `rrf_k`, `rrf_weight`, `agreement_boost`,
or reranking. Those come from the plan. Preference and plan are two independent axes: the plan
decides *which* strategies and *how to fuse*, the preference decides *how forgiving the lexical
strategy is*.

## Configuration reality check

Consumed at runtime:

| Key | Env | Where it is read |
|-----|-----|------------------|
| vector profile (`VectorProfile`: `modelKey`, `dimensions`, `similarity`) | not a Core setting: `IVectorProfileProvider::current()`, bound by a module (AI: `ActiveEmbeddingProfileProvider`, from `features.embeddings.enabled` and `features.embeddings.serving_model`) | `FallbackSearchPlanner`, engines, `ElasticsearchTranslator`, `VectorSearchAvailability`, `Searchable` |
| vector profile floor (`VectorProfile::$minSimilarity`) | not a Core setting: the profile provider fills it (AI: `min_similarity` of the embedding model profile) | `ElasticsearchEngine`, `DatabaseEngine` via `similarityFloor()` |
| `search.analyzers` | `SEARCH_ANALYZER_IT`, `SEARCH_ANALYZER_EN` | per-locale text mappings |
| `core.search.reranker.enabled` | runtime setting | `EnsembleSearchService` (plan fallback) |
| `core.search.reranker.top_k` | runtime setting | `EnsembleSearchService` |
| `core.search.reranker.weight` | runtime setting | `EnsembleSearchService` (rerank blend when the plan sets none) |
| `core.search.adaptive_tuning` | runtime setting | `RetrievalTuningProfile` (switch) |
| `core.search.request_words` | none (config, per language) | `SearchQueryAnalyzer::withoutRequestWords()` |
| `core.search.recency_windows_days` | none (code default `[90, 365]`) | `DateExpressionResolver::recencyWindows()` |
| `core.search.recency_min_results` | none (code default `3`) | `AdvancedSearchService` (recency widening) |
| `core.search.debug_timings` | runtime setting | `AdvancedSearchService` (adds `meta['timings']`) |
| `core.search.variants.*` | runtime settings | `VariantFusionOptions::fromConfig()`, see [Query variants](#query-variants) |
| `search_tuning.*` | — (committed file) | `RetrievalTuningProfile`, `test:ai:tune-retrieval` |
| `search.text_matching.*` | — | `TextMatchOptionsResolver` |

Declared but **not read by any code today** (do not document them as working knobs):

| Key | Env | Status |
|-----|-----|--------|
| `plan.retry_policy.*` | — | produced by both planners, validated by the AI planner, consumed by nobody |

## Evaluation is an offline loop

`test:ai:evaluate-application-content` (end-to-end ordering) and `test:ai:evaluate-retrieval-strategies`
(per-strategy ordering, reranker off and on) score the real pipeline against committed relevance
datasets. **No runtime code reads the produced reports.** The loop is: run the command, read the
metrics, change code or configuration in a reviewed commit, re-run. Committed baselines are
regression gates in CI, not inputs to the algorithm.

See `Modules/AI/docs/rag/MODULE.md` for datasets, metrics and baseline locations.

## Common failure modes

| Symptom | Check |
|---------|-------|
| `strategies_executed = 1` when vectors were expected | digits in the query, a vector profile available (AI `features.embeddings.enabled` on), AI module present, engine kNN support |
| `reranked = false` | reranker service reachable; look for the `Reranker failed` warning (its context carries the reranker's own report context, such as a `request_id`, when the failure has one) |
| `unsupported_driver = true` | Scout driver is not an orchestration-capable `ISearchEngine` |
| `meta.vector_disabled` = `disabled` | no vector profile: the AI module is absent, `features.embeddings.enabled` is off, or `features.embeddings.serving_model` names an unknown model (logged once per key) |
| `meta.vector_disabled` = `suspended` | an embedding model switch runs or failed: `ai:embeddings:status`, then `ai:embeddings:switch --resume` or `--abandon` |
| `meta.vector_disabled` = `dimension_mismatch` | the index maps another length than the profile's `dimensions`: finish the switch, or recreate the index |
| `meta.vector_disabled` = `no_vectors` | nothing embedded with the serving model yet: run `ai:embeddings:repair --all` |
| Vector results are noise | records with embeddings but none of the active `model_key`; run `ai:embeddings:repair --stale` |
| Hybrid ranks worse than keyword alone | measure with `test:ai:evaluate-retrieval-strategies` before changing weights |
| A dated query returns results outside the date | `meta['date_filter']`: `applied: false` means the search widened to no filter (too few hits) or the engine refused the field (`reason`); the model must declare `$searchDateField` |
| A query with a date is not narrowed | the model declares no `$searchDateField`, the request already filters on that field, or the pattern does not match (a year needs a preposition: "of 2024") |
| `scout:check-index` reports a missing `.exact` sub-field | the index predates the sub-field: run `scout:rebuild "{Model}"`, see [Rebuilding indexes](#rebuilding-indexes-scoutrebuild) |
| Fewer or more vector matches after setting a floor | `VectorProfile::similarityFloor()` for the active profile; on MySQL, SQLite and Oracle it replaces the fixed 0.7 cut |
| Ranking changed after flipping `search.adaptive_tuning` | read `meta['tuning']` (profile version, query class); switch it off to return to L0 without a deploy |

## Upgrading

Changes of the retrieval improvements that touch an installation already running:

1. **Rebuild the search indexes.** The text fields of a model get the `exact` sub-field only when the index is built.
   Until then `scout:check-index` lists the index as stale and queries behave as they did (no exact field is used).
   Run `scout:rebuild` (every searchable model) or `scout:rebuild "{Model}"`, see
   [Rebuilding indexes](#rebuilding-indexes-scoutrebuild).
2. **Re-embed after a header.** A model that starts declaring `embedHeader()` changes the content hash of every row, so
   all its contents are embedded again on their next embedding pass (a save, a reindex, a model switch). On a large
   installation that is a cost: reindex off peak. `ai:embeddings:repair` does not do it.
3. **MySQL and SQLite behaviour change.** A `cosine` profile with a `minSimilarity` replaces the fixed 0.7 cut of the
   database engine. Profiles without a floor keep the 0.7 cut; PostgreSQL with pgvector never had it.
4. **No action needed** for dates and request words: a model without `$searchDateField` is unaffected, and the request
   word lists only shorten the keyword query.

### Rebuilding indexes (`scout:rebuild`)

After a change to what a model declares for its index (a new sub-field, a new language, a changed field type),
`scout:rebuild {model?}` brings the indexes back in sync in one run. Without a model it covers every model that
implements `ISearchableModel`. Per model, in order:

1. **State.** The same check as `scout:check-index` (`SearchIndexInspector`): the index exists and its live mapping
   matches the declared one. A model whose engine keeps no index of its own (the database engine) and an index already
   in sync are skipped, with a line saying why.
2. **In place, no downtime.** The mapping is patched (`syncMapping`, as `scout:sync-mapping`, on engines that have it),
   the model is reindexed in the command (the work of `scout:reindex`, not queued) and the state is read again. The model
   **fails** when the mapping cannot be patched (a changed field type, or a missing index), the reindex throws, or the
   index is still out of sync afterwards.
3. **Rebuild, with downtime.** The failed models are listed with their index name and the number of records the import
   will write, and the command asks once for all of them. Once confirmed, each index is deleted, created from the
   model's mapping and imported again (the steps of `scout:delete-index`, `scout:index` and `scout:import`), then
   checked. **Search on such a model returns nothing from the delete until its import ends.**

A table closes the run with the outcome of each model: `skipped`, `synced` (mapping patched and reindexed), `reindexed`
(reindex alone, on an engine without mapping sync), `queued (unverified)`, `rebuilt` or `failed`.

| Option | Effect |
|--------|--------|
| `--dry-run` | reads the state only and prints what the in-place step and the rebuild would do; changes nothing, asks nothing, exits with success |
| `--force` | rebuilds the failed models without asking |
| `--queue` | queues the reindex (`ReindexSearchJob`) instead of running it and skips the second check, so the result is not verified; a model can then fail only on the mapping sync |
| `--no-interaction` | without `--force`, the rebuild is **not** run: the command says so and exits with failure |

Exit code: success when every model ends in sync or skipped; failure when a model failed and was not rebuilt (the rebuild
was declined, or not confirmed in a non-interactive run), when a rebuild did not bring the index in sync, or on an error.
The command refuses to start while `ISearchMaintenanceGuard::blockedReason()` gives a reason. Core binds a guard that
never blocks; a module whose own work rebuilds indexes (an embedding model switch) can bind one that blocks during it.

**Embeddings are not touched.** They live in database rows, not in the search index, so a rebuild neither drops nor
regenerates them. Content whose embedding text changed is embedded again by the bulk reindex only when the embeddings
feature is on and a queue worker runs; `ai:embeddings:repair` does not detect such changes.

The steps by hand, for a single model or an engine the command does not cover: `scout:sync-mapping "{Model}"`, then
`scout:reindex "{Model}"` and `scout:check-index "{Model}"`; when the mapping cannot be patched,
`scout:delete-index "{Model}"`, `scout:index "{Model}"` and `scout:import "{Model}"`.

### Syncing recent changes (`scout:sync`)

`scout:sync {model} {--id=} {--from=}` sends a model's records to its index again, without rebuilding anything. It
takes the records `scout:import` would index, trashed ones included, and narrows them:

- `--id`: that record only;
- `--from`: the records updated after that date;
- neither: the records updated after the last indexing, as the model's engine reports it. When the engine cannot tell
  (an engine other than Core's own, an empty index, a failed lookup), every record is synced.

Each record is indexed again, except a trashed one, which is removed from the index unless `scout.soft_delete` keeps
trashed documents flagged in it, as Scout does when a record is deleted. With `scout.queue` on, the work is queued.
The model must implement `ISearchableModel`, which every model with Core's `Searchable` trait declares (PHPStan and the
app test `SearchableModelsImplementTheContractTest` check it).

## FAQ prompts for RAG

- How many retrieval strategies run for a query with a number in it?
- Why is vector search inactive, and where does the vector profile come from?
- What does `meta.vector_disabled` mean, and what are its reasons?
- How does PostgreSQL store vectors of two embedding models, and which index serves a query?
- Does `matching=tolerant` change how results are fused?
- Where is the reranker blend defined?
- What does the `search.adaptive_tuning` setting change, and how do I tell from a response?
- Which query class does a query with an invoice code fall into?
- Which search configuration keys are declared but unused?
- Do the evaluation reports influence search at runtime?
- How does a model declare the date a query like "reports of 2024" filters on, and what happens when nothing matches?
- What is `meta['date_filter']` and how do the recency windows widen?
- Which words are removed from the keyword query, and why does the vector query keep them?
- What is the `exact` sub-field, and why does `scout:check-index` report an index as stale after the upgrade?
- What does `scout:rebuild` do, when does it drop an index, and what happens to search meanwhile?
- On which scale is `minSimilarity`, and how does each engine apply it?
- How does a model add an embedding context header, and what does it do to the content hash?
