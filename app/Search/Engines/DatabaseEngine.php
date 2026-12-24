<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Engines;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use InvalidArgumentException;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\Contracts\IReportsVectorSimilarity;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Search\DTOs\VectorProfile;
use Laraplate\Core\Search\Services\DatabaseTextMatchCompiler;
use Laraplate\Core\Search\Services\TextMatchOptionsResolver;
use Laraplate\Core\Search\Support\OracleTextIndexes;
use Laraplate\Core\Search\Support\PgvectorProfileIndex;
use Laraplate\Core\Search\Support\ScoutWheres;
use Laraplate\Core\Search\Support\VectorProfileContext;
use Laraplate\Core\Search\Traits\CommonEngineFunctions;
use Laraplate\Core\Support\Db2Drivers;
use Laravel\Scout\Builder;
use Laravel\Scout\Engines\DatabaseEngine as BaseDatabaseEngine;
use Override;

final class DatabaseEngine extends BaseDatabaseEngine implements IReportsVectorSimilarity, ISearchEngine
{
    use CommonEngineFunctions;

    /**
     * The cosine a vector match must exceed on MySQL, SQLite and Oracle when the profile sets no floor.
     */
    private const float BUILT_IN_COSINE_CUT = 0.7;

    /**
     * Whether the Oracle embeddings table has its native `embedding_vector` column, read once.
     */
    private ?bool $oracleVectorColumn = null;

    public function checkIndex(string|Model $model): bool
    {
        return true;
    }

    /**
     * The cosine behind the `_score` of a vector match, for a `cosine` profile only. MySQL, SQLite and
     * Oracle score with the cosine itself; pgvector scores `1 / (1 + distance)` with the cosine distance
     * `1 - cosine`. Other similarity functions are not computed here as such, so they give none.
     *
     * It receives no model, so it reads the driver of the connection of the embeddings model, which owns the vectors it scores.
     */
    #[Override]
    public function vectorSimilarity(float $score, VectorProfile $profile): ?float
    {
        if ($profile->similarity !== 'cosine') {
            return null;
        }

        if ($this->getDatabaseDriver() !== 'pgsql') {
            return $score;
        }

        return $score > 0.0 ? 2.0 - 1.0 / $score : null;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function createIndex(mixed $name, array $options = [], bool $force = false): void
    {
        parent::createIndex($name, $options);
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return [];
    }

    public function ping(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        return [];
    }

    public function sync(string $modelClass, ?int $id = null, ?string $from = null): int
    {
        return 0;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildSearchFilters(array $filters): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSearchMapping(Model $model): array
    {
        return [];
    }

    public function reindex(string $modelClass): void {}

    /**
     * This engine offers vector search; whether a given model's connection can actually run a vector query is
     * a different question, answered by the parent's own `supportsVectorSearch($model)` probe, which is left
     * exactly as Scout declares it.
     */
    public function offersVectorSearch(): bool
    {
        return true;
    }

    public function supportsOrchestratedSearch(): bool
    {
        return true;
    }

    public function supportsOrchestratedVectorSearch(): bool
    {
        return true;
    }

    public function textMatchCapabilities(): array
    {
        return [
            'portable' => [
                'typo_tolerance' => false,
                'prefix' => true,
                'exact_match_boost' => false,
                'operator' => false,
                'required_terms' => true,
                'required_phrases' => true,
            ],
            'pgsql_pg_trgm' => [
                'typo_tolerance' => true,
                'prefix' => true,
                'similarity_threshold' => true,
                'requires' => 'pg_trgm extension and SEARCH_DATABASE_PG_TRGM_ENABLED=true',
            ],
            'oracle_text' => [
                'typo_tolerance' => true,
                'prefix' => true,
                'operator' => true,
                'similarity_threshold' => true,
                'degraded' => ['exact_match_boost'],
                'requires' => 'an Oracle Text CONTEXT index on the column (MigrateUtils::fuzzyIndex); other columns stay portable',
            ],
            Db2Drivers::FAMILY => [
                'typo_tolerance' => false,
                'prefix' => true,
                'degraded' => ['typo_tolerance', 'exact_match_boost', 'operator'],
            ],
        ];
    }

    /**
     * @param  Builder<covariant Model>  $builder
     */
    public function search(Builder $builder): mixed
    {
        if ($this->runsVectorSearch($builder)) {
            $models = $this->vectorModels($builder, $builder->limit);

            return [
                'results' => $models,
                'total' => $models->count(),
            ];
        }

        return parent::search($this->withoutVectorWheres($builder));
    }

    public function paginateUsingDatabase(Builder $builder, $perPage, $pageName, $page): LengthAwarePaginator
    {
        if (! $this->runsVectorSearch($builder)) {
            return parent::paginateUsingDatabase($this->withoutVectorWheres($builder), $perPage, $pageName, $page);
        }

        $page = (int) ($page ?: Paginator::resolveCurrentPage($pageName));
        $perPage = (int) ($perPage ?: $builder->model->getPerPage());
        $matches = $this->filterVectorMatchesByModelConstraints(
            $builder,
            $this->vectorMatches($builder, PHP_INT_MAX),
        );
        $page_matches = array_slice($matches, max(0, ($page - 1) * $perPage), $perPage);

        return new LengthAwarePaginator(
            items: $this->vectorModelsFromMatches($builder, $page_matches),
            total: count($matches),
            perPage: $perPage,
            currentPage: $page,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => $pageName,
            ],
        );
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $prefixColumns
     * @param  list<string>  $fullTextColumns
     * @return EloquentBuilder<Model>
     */
    #[Override]
    protected function initializeSearchQuery(Builder $builder, array $columns, array $prefixColumns = [], array $fullTextColumns = []): EloquentBuilder
    {
        /** @var EloquentBuilder<Model> $query */
        $query = method_exists($builder->model, 'newScoutQuery')
            ? $builder->model->newScoutQuery($builder)
            : $builder->model->newQuery();

        if (blank($builder->query)) {
            return $query;
        }

        $driver = $builder->modelConnectionType();
        $options = app(TextMatchOptionsResolver::class)->forBuilder($builder);
        $compiler = app(DatabaseTextMatchCompiler::class);
        $use_pg_trgm = $driver === 'pgsql' && (bool) config('search.text_matching.database.pgsql_trigram_enabled', false);
        $oracle_text_columns = $driver === 'oracle'
            ? app(OracleTextIndexes::class)->columns($builder->model->getConnection(), $builder->model->getTable())
            : [];

        return $query->where(function (EloquentBuilder $query) use ($builder, $columns, $fullTextColumns, $driver, $options, $compiler, $use_pg_trgm, $oracle_text_columns): void {
            $free_query = $options->query !== '' || $options->requiredTerms !== [] || $options->requiredPhrases !== []
                ? $options->query
                : $builder->query;
            $can_search_primary_key = ctype_digit($free_query)
                && in_array($builder->model->getKeyType(), ['int', 'integer'], true)
                && ($driver !== 'pgsql' || $free_query <= PHP_INT_MAX)
                && in_array($builder->model->getScoutKeyName(), $columns, true);

            if ($free_query !== '') {
                $query->where(function (EloquentBuilder $free) use ($builder, $columns, $fullTextColumns, $driver, $options, $compiler, $use_pg_trgm, $oracle_text_columns, $free_query, $can_search_primary_key): void {
                    if ($can_search_primary_key) {
                        $free->orWhere($builder->model->getQualifiedKeyName(), $free_query);
                    }

                    foreach ($columns as $column) {
                        if (in_array($column, $fullTextColumns, true)
                            || ($can_search_primary_key && $column === $builder->model->getScoutKeyName())) {
                            continue;
                        }

                        $qualified = $builder->model->qualifyColumn($column);
                        $wrapped = $free->getQuery()->getGrammar()->wrap($qualified);
                        $compiled = $compiler->compile(
                            $use_pg_trgm ? 'pgsql' : $driver,
                            $wrapped,
                            $free_query,
                            $options,
                            in_array(mb_strtolower($column), $oracle_text_columns, true),
                        );
                        $free->orWhereRaw($compiled['sql'], $compiled['bindings']);
                    }

                    if ($fullTextColumns !== []) {
                        $free->orWhereFullText(
                            array_map(fn (string $column): string => $builder->model->qualifyColumn($column), $fullTextColumns),
                            $free_query,
                            $this->getFullTextOptions($builder),
                        );
                    }
                });
            }

            foreach ([...$options->requiredTerms, ...$options->requiredPhrases] as $required) {
                $query->where(function (EloquentBuilder $required_query) use ($builder, $columns, $required, $driver, $compiler): void {
                    foreach ($columns as $column) {
                        $qualified = $builder->model->qualifyColumn($column);
                        $wrapped = $required_query->getQuery()->getGrammar()->wrap($qualified);
                        $like = $compiler->like($driver, $wrapped, '%' . $required . '%');
                        $required_query->orWhereRaw($like['sql'], $like['bindings']);
                    }
                });
            }
        });
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @return list<array<string, mixed>>
     */
    private function performVectorSearch(Builder $builder, ?int $limit = null): array
    {
        $query_vector = $this->extractVectorFromBuilder($builder);
        $model = $builder->model;
        $driver = $this->getDatabaseDriver($model);
        $candidate_ids = $this->vectorCandidateIds($builder);

        return match ($driver) {
            'pgsql' => $this->performPostgreSQLVectorSearch($query_vector, $model, $builder, $limit, $candidate_ids),
            'mysql', 'mariadb' => $this->performMySQLVectorSearch($query_vector, $model, $builder, $limit, $candidate_ids),
            'sqlite' => $this->performSQLiteVectorSearch($query_vector, $model, $builder, $limit, $candidate_ids),
            'oracle' => $this->performOracleVectorSearch($query_vector, $model, $builder, $limit, $candidate_ids),
            default => throw new InvalidArgumentException('Vector search not supported for driver: ' . $driver),
        };
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @return EloquentCollection<int, Model>
     */
    private function vectorModels(Builder $builder, ?int $limit = null): EloquentCollection
    {
        return $this->vectorModelsFromMatches($builder, $this->vectorMatches($builder, $limit));
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @param  list<array{model_id: mixed, score: float}>  $matches
     * @return EloquentCollection<int, Model>
     */
    private function vectorModelsFromMatches(Builder $builder, array $matches): EloquentCollection
    {
        $ids = array_values(array_unique(array_map(static fn (array $match): mixed => $match['model_id'], $matches)));

        if ($ids === []) {
            return $builder->model->newCollection();
        }

        $models = $this->constrainedVectorModelQuery($builder, $ids)
            ->get()
            ->keyBy(static fn (Model $model): string => (string) $model->getKey());
        $ordered = [];

        foreach ($matches as $match) {
            $model = $models->get((string) $match['model_id']);

            if (! $model instanceof Model) {
                continue;
            }

            $model->setAttribute('_score', $match['score']);
            $ordered[] = $model;
        }

        return $builder->model->newCollection($ordered);
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @param  list<array{model_id: mixed, score: float}>  $matches
     * @return list<array{model_id: mixed, score: float}>
     */
    private function filterVectorMatchesByModelConstraints(Builder $builder, array $matches): array
    {
        $ids = array_values(array_unique(array_map(static fn (array $match): mixed => $match['model_id'], $matches)));

        if ($ids === []) {
            return [];
        }

        $valid_ids = array_flip(array_map(
            static fn (mixed $id): string => (string) $id,
            $this->constrainedVectorModelQuery($builder, $ids)
                ->pluck($builder->model->getKeyName())
                ->all(),
        ));

        if ($valid_ids === []) {
            return [];
        }

        return array_values(array_filter(
            $matches,
            static fn (array $match): bool => isset($valid_ids[(string) $match['model_id']]),
        ));
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @return list<array{model_id: mixed, score: float}>
     */
    private function vectorMatches(Builder $builder, ?int $limit = null): array
    {
        $rows = $this->performVectorSearch($builder, $limit);
        $matches = [];

        foreach ($rows as $row) {
            $model_id = $row['model_id'] ?? null;

            if (! is_scalar($model_id)) {
                continue;
            }

            $score = match (true) {
                is_numeric($row['similarity_score'] ?? null) => (float) $row['similarity_score'],
                is_numeric($row['distance'] ?? null) => 1.0 / (1.0 + (float) $row['distance']),
                default => 1.0,
            };

            $matches[] = [
                'model_id' => $model_id,
                'score' => $score,
            ];
        }

        return $matches;
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @param  list<mixed>  $ids
     * @return EloquentBuilder<Model>
     */
    private function constrainedVectorModelQuery(Builder $builder, array $ids): EloquentBuilder
    {
        return $this->constrainedVectorCandidateQuery($builder)->whereKey($ids);
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @return EloquentBuilder<Model>
     */
    private function constrainedVectorCandidateQuery(Builder $builder): EloquentBuilder
    {
        $query = $this->baseVectorModelQuery($builder);
        $vector_fields = array_flip(['vector', 'embedding', $this->resolveVectorField($builder->model)]);

        if ($builder->callback !== null) {
            call_user_func($builder->callback, $query, $builder, $builder->query);
        } else {
            foreach (array_diff_key(ScoutWheres::map($builder), $vector_fields) as $key => $value) {
                if ($key === '__soft_deleted') {
                    continue;
                }

                $query->where($key, '=', $value);
            }

            foreach ($builder->whereIns as $key => $values) {
                $query->whereIn($key, $values);
            }

            foreach ($builder->whereNotIns as $key => $values) {
                $query->whereNotIn($key, $values);
            }
        }

        if ($builder->queryCallback !== null) {
            call_user_func($builder->queryCallback, $query);
        }

        return $this->constrainForSoftDeletes($builder, $query);
    }

    /**
     * @param  Builder<covariant Model>  $builder
     * @return EloquentBuilder<Model>
     */
    private function baseVectorModelQuery(Builder $builder): EloquentBuilder
    {
        if ($builder->query === '*' || blank($builder->query) || ! method_exists($builder->model, 'toSearchableArray')) {
            /** @var EloquentBuilder<Model> */
            return $builder->model->newQuery();
        }

        /** @var array<string, mixed> $searchable */
        $searchable = $builder->model->toSearchableArray();

        // Scout declares both as a bare `array`; they are column names, and the
        // parent signature asks for list<string>.
        /** @var list<string> $prefix_columns */
        $prefix_columns = array_values($this->getPrefixColumns($builder));

        /** @var list<string> $full_text_columns */
        $full_text_columns = array_values($this->getFullTextColumns($builder));

        /** @var EloquentBuilder<Model> */
        return $this->initializeSearchQuery(
            $builder,
            array_keys($searchable),
            $prefix_columns,
            $full_text_columns,
        );
    }

    /**
     * The candidate keys as a derived-table subquery, so the embeddings query binds the candidate filters
     * and not one placeholder per candidate. A derived table, not a bare `whereIn` subquery: MySQL rejects
     * LIMIT inside IN, and a callback may add one. Across connections no subquery can reach the model
     * table, so the keys are fetched.
     *
     * @param  Builder<covariant Model>  $builder
     * @return list<mixed>|QueryBuilder|null
     */
    private function vectorCandidateIds(Builder $builder): array|QueryBuilder|null
    {
        if (! $this->hasVectorCandidateConstraints($builder)) {
            return null;
        }

        $candidates = $this->constrainedVectorCandidateQuery($builder);
        $key_name = $builder->model->getKeyName();

        if ((new ModelEmbedding)->getConnection()->getName() !== $builder->model->getConnection()->getName()) {
            return $candidates->pluck($key_name)->all();
        }

        $inner = $candidates->select($builder->model->getQualifiedKeyName())->toBase();

        return $inner->newQuery()->fromSub($inner, 'vector_candidates')->select($key_name);
    }

    /**
     * @param  Builder<covariant Model>  $builder
     */
    private function hasVectorCandidateConstraints(Builder $builder): bool
    {
        if ($builder->callback !== null || $builder->queryCallback !== null) {
            return true;
        }

        if ($builder->query !== '*' && ! blank($builder->query) && method_exists($builder->model, 'toSearchableArray')) {
            return true;
        }

        $vector_fields = array_flip(['vector', 'embedding', $this->resolveVectorField($builder->model)]);

        return array_diff_key(ScoutWheres::map($builder), $vector_fields) !== []
            || $builder->whereIns !== []
            || $builder->whereNotIns !== [];
    }

    /**
     * @param  list<float>  $queryVector
     * @param  Builder<covariant Model>  $builder
     * @return list<array<string, mixed>>
     */
    private function performPostgreSQLVectorSearch(array $queryVector, Model $model, Builder $builder, ?int $limit = null, array|QueryBuilder|null $candidateIds = null): array
    {
        $candidateIds ??= $this->vectorCandidateIds($builder);

        if ($candidateIds === []) {
            return [];
        }

        $query = $this->postgreSQLVectorSearchQuery($queryVector, $model, $candidateIds);

        if ($limit !== null) {
            $query->limit($limit);
        }

        /** @var list<array<string, mixed>> */
        return $query
            ->get()
            ->toArray();
    }

    /**
     * @param  list<float>  $queryVector
     * @return EloquentBuilder<ModelEmbedding>
     */
    private function postgreSQLVectorSearchQuery(array $queryVector, Model $model, array|QueryBuilder|null $candidateIds = null): EloquentBuilder
    {
        $vector_string = '[' . implode(',', $queryVector) . ']';

        // The cast, the model filter and the operator mirror the partial index of the profile
        // (PgvectorProfileIndex): any difference and the planner scans the table instead.
        $profile = VectorProfileContext::get();

        if (! $profile instanceof VectorProfile) {
            throw new InvalidArgumentException('A vector profile is required to search vectors on PostgreSQL, and none is available.');
        }

        if ($profile->dimensions < 1) {
            throw new InvalidArgumentException('The dimensions of the vector profile must be a positive number to search vectors on PostgreSQL.');
        }

        $dimensions = $profile->dimensions;
        $operator = PgvectorProfileIndex::distanceOperator($profile->similarity);
        $distance = "\"embedding\"::vector({$dimensions}) {$operator} ?::vector";

        $query = ModelEmbedding::query()
            ->where('model_type', $model::class)
            ->selectRaw("*, {$distance} AS distance", [$vector_string])
            ->orderByRaw($distance, [$vector_string]);

        $model_key = $profile->modelKey;

        if ($model_key !== '') {
            // A literal, not a binding: the partial index predicate is one, and a generic plan
            // cannot prove that a parameter implies it.
            $query->whereRaw('"model_key" = ' . PgvectorProfileIndex::quoteLiteral($model_key));
        } else {
            // Without a model filter, rows of other lengths would make the cast fail.
            $query->whereRaw("vector_dims(\"embedding\") = {$dimensions}");
        }

        $floor = $this->cosineFloor();

        if ($floor !== null) {
            // The cosine distance is `1 - cosine`: a cosine of at least the floor is a distance of at most `1 - floor`.
            $query->whereRaw("{$distance} <= ?", [$vector_string, 1.0 - $floor]);
        }

        if ($candidateIds !== null) {
            $query->whereIn('model_id', $candidateIds);
        }

        return $query;
    }

    /**
     * @param  list<float>  $queryVector
     * @param  Builder<covariant Model>  $builder
     * @return list<array<string, mixed>>
     */
    private function performMySQLVectorSearch(array $queryVector, Model $model, Builder $builder, ?int $limit = null, array|QueryBuilder|null $candidateIds = null): array
    {
        $candidateIds ??= $this->vectorCandidateIds($builder);

        if ($candidateIds === []) {
            return [];
        }

        $query = $this->mySQLVectorSearchQuery($queryVector, $model, $candidateIds);

        if ($limit !== null) {
            $query->limit($limit);
        }

        /** @var list<array<string, mixed>> */
        return $query
            ->get()
            ->toArray();
    }

    /**
     * MySQL and MariaDB: the cosine computed in SQL on the JSON `embedding`. The two vectors are unpacked
     * with JSON_TABLE and their elements paired by position (`FOR ORDINALITY`), so each product is
     * `a[i] * b[i]`. Rows of another length get no similarity, as on Oracle and in PHP: models of different
     * lengths share the table. No vector index: an exact scan of the rows of the model.
     *
     * @param  list<float>  $queryVector
     * @return EloquentBuilder<ModelEmbedding>
     */
    private function mySQLVectorSearchQuery(array $queryVector, Model $model, array|QueryBuilder|null $candidateIds = null): EloquentBuilder
    {
        $query_vector_json = json_encode($queryVector, JSON_THROW_ON_ERROR);
        $floor = $this->cosineFloor();

        $query = ModelEmbedding::query()
            ->where('model_type', $model::class)
            ->selectRaw(
                "*,
                CASE WHEN JSON_LENGTH(embedding) = ? THEN (
                    SELECT SUM(a.value * b.value) /
                    (SQRT(SUM(a.value * a.value)) * SQRT(SUM(b.value * b.value)))
                    FROM JSON_TABLE(?, '$[*]' COLUMNS (ordinal FOR ORDINALITY, value DOUBLE PATH '$')) a
                    JOIN JSON_TABLE(embedding, '$[*]' COLUMNS (ordinal FOR ORDINALITY, value DOUBLE PATH '$')) b
                        ON b.ordinal = a.ordinal
                ) END AS similarity_score",
                [count($queryVector), $query_vector_json],
            )
            ->having('similarity_score', $floor === null ? '>' : '>=', $floor ?? self::BUILT_IN_COSINE_CUT)
            ->orderBy('similarity_score', 'desc');

        $this->whereServingModel($query);

        if ($candidateIds !== null) {
            $query->whereIn('model_id', $candidateIds);
        }

        return $query;
    }

    /**
     * @param  list<float>  $queryVector
     * @param  Builder<covariant Model>  $builder
     * @return list<array<string, mixed>>
     */
    private function performSQLiteVectorSearch(array $queryVector, Model $model, Builder $builder, ?int $limit = null, array|QueryBuilder|null $candidateIds = null): array
    {
        $candidateIds ??= $this->vectorCandidateIds($builder);
        $limit ??= (int) ($builder->limit ?? 10);

        if ($limit <= 0 || $candidateIds === []) {
            return [];
        }

        /** @var list<array{id: int|null, similarity_score: float, embedding: list<float>}> $results */
        $results = [];
        $floor = $this->cosineFloor();
        $query = ModelEmbedding::query()->where('model_type', $model::class);
        $this->whereServingModel($query);

        if ($candidateIds !== null) {
            $query->whereIn('model_id', $candidateIds);
        }

        foreach ($query->lazy(100) as $embedding) {
            $stored_embedding = $embedding->embedding ?? [];

            if (! is_array($stored_embedding)) {
                $stored_embedding = [];
            }

            /** @var list<float> $normalized_embedding */
            $normalized_embedding = array_values(array_map(
                static fn (mixed $value): float => (float) $value,
                $stored_embedding,
            ));

            $similarity = $this->calculateCosineSimilarity($queryVector, $normalized_embedding);

            if ($floor === null ? $similarity <= self::BUILT_IN_COSINE_CUT : $similarity < $floor) {
                continue;
            }

            $results[] = [
                'id' => $embedding->id,
                'model_id' => $embedding->model_id,
                'similarity_score' => $similarity,
                'embedding' => $normalized_embedding,
            ];

            usort($results, static fn (array $left, array $right): int => $right['similarity_score'] <=> $left['similarity_score']);

            if ($limit < count($results)) {
                array_pop($results);
            }
        }

        return $results;
    }

    /**
     * Oracle: the cosine computed in SQL on `embedding_vector`, the INVISIBLE `VECTOR` column the embeddings
     * migration adds from 23ai, kept in step with the JSON `embedding` by a trigger. Without that column (an
     * older Oracle) the vectors are compared in PHP, as on SQLite. No vector index: an exact scan of the rows
     * of the model.
     *
     * @param  list<float>  $queryVector
     * @param  Builder<covariant Model>  $builder
     * @param  list<mixed>|QueryBuilder|null  $candidateIds
     * @return list<array<string, mixed>>
     */
    private function performOracleVectorSearch(array $queryVector, Model $model, Builder $builder, ?int $limit = null, array|QueryBuilder|null $candidateIds = null): array
    {
        if (! $this->oracleHasVectorColumn()) {
            return $this->performSQLiteVectorSearch($queryVector, $model, $builder, $limit, $candidateIds);
        }

        $candidateIds ??= $this->vectorCandidateIds($builder);

        if ($candidateIds === []) {
            return [];
        }

        $query = $this->oracleVectorSearchQuery($queryVector, $model, $candidateIds);

        if ($limit !== null) {
            $query->limit($limit);
        }

        /** @var list<array<string, mixed>> */
        return $query
            ->get()
            ->toArray();
    }

    /**
     * Rows of another length get no similarity instead of an error: VECTOR_DISTANCE refuses vectors of
     * different dimensions, and models of different lengths share the table. The score is the cosine, as
     * on MySQL and SQLite, and so is the cut: the profile floor, or the built-in one without it. The query
     * vector is bound as its JSON text; yajra/laravel-oci8 sends a string over 3999 characters as a CLOB, so
     * a 3072-dimension vector (35 KB) binds like any other.
     *
     * @param  list<float>  $queryVector
     * @param  list<mixed>|QueryBuilder|null  $candidateIds
     * @return EloquentBuilder<ModelEmbedding>
     */
    private function oracleVectorSearchQuery(array $queryVector, Model $model, array|QueryBuilder|null $candidateIds = null): EloquentBuilder
    {
        $column = ModelEmbedding::query()->getQuery()->getGrammar()->wrap('embedding_vector');
        $similarity = sprintf(
            '1 - CASE WHEN VECTOR_DIMENSION_COUNT(%1$s) = ? THEN VECTOR_DISTANCE(%1$s, TO_VECTOR(?), COSINE) END',
            $column,
        );

        $scored = ModelEmbedding::query()
            ->select(['id', 'model_id'])
            ->selectRaw("({$similarity}) AS similarity_score", [count($queryVector), json_encode($queryVector, JSON_THROW_ON_ERROR)])
            ->where('model_type', $model::class);

        $this->whereServingModel($scored);

        if ($candidateIds !== null) {
            $scored->whereIn('model_id', $candidateIds);
        }

        $floor = $this->cosineFloor();

        return ModelEmbedding::query()
            ->fromSub($scored, 'scored')
            ->where('similarity_score', $floor === null ? '>' : '>=', $floor ?? self::BUILT_IN_COSINE_CUT)
            ->orderByDesc('similarity_score');
    }

    /**
     * Restricts `$query` to the rows of the model key of the vector profile in force, when it names
     * one: during and right after an embedding model switch the table also holds the rows of other
     * models (the target being embedded, the previous one being deleted), which must never be scored
     * against a query vector of the serving model. Without a model key every row stays.
     *
     * @param  EloquentBuilder<ModelEmbedding>  $query
     */
    private function whereServingModel(EloquentBuilder $query): void
    {
        $profile = VectorProfileContext::get();

        if ($profile instanceof VectorProfile && $profile->modelKey !== '') {
            $query->where('model_key', $profile->modelKey);
        }
    }

    private function oracleHasVectorColumn(): bool
    {
        $model = new ModelEmbedding();

        return $this->oracleVectorColumn ??= $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'embedding_vector');
    }

    /**
     * The profile floor where this engine can apply it: every driver here measures the cosine (pgvector
     * through the cosine distance of a `cosine` profile, MySQL, SQLite and Oracle by computing it whatever the
     * profile says), so the floor applies to a `cosine` profile only. For any other similarity function
     * there is no floor, and MySQL, SQLite and Oracle keep their built-in cut: a floor read on another scale would
     * cut the wrong rows.
     */
    private function cosineFloor(): ?float
    {
        $profile = VectorProfileContext::get();

        return $profile instanceof VectorProfile && $profile->similarity === 'cosine' ? $profile->similarityFloor() : null;
    }

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private function calculateCosineSimilarity(array $a, array $b): float
    {
        if ($a === [] || $b === [] || count($a) !== count($b)) {
            return 0.0;
        }

        $dot_product = 0.0;
        $norm_a = 0.0;
        $norm_b = 0.0;
        $counter = count($a);

        for ($i = 0; $i < $counter; $i++) {
            $dot_product += $a[$i] * $b[$i];
            $norm_a += $a[$i] * $a[$i];
            $norm_b += $b[$i] * $b[$i];
        }

        if ($norm_a === 0.0 || $norm_b === 0.0) {
            return 0.0;
        }

        return $dot_product / (sqrt($norm_a) * sqrt($norm_b));
    }

    /**
     * The driver name of the connection the model uses, or of the embeddings model without one.
     *
     * `config('database.default')` is a connection name, which only equals the driver by coincidence.
     */
    private function getDatabaseDriver(?Model $model = null): string
    {
        $connection = ($model ?? new ModelEmbedding)->getConnection();

        return $connection->getDriverName();
    }

    /**
     * Whether the builder runs the vector arm: a semantic search on a Db2 connection has none, so it
     * falls back to the keyword path like any other text query.
     *
     * @param  Builder<covariant Model>  $builder
     */
    private function runsVectorSearch(Builder $builder): bool
    {
        return $this->isVectorSearch($builder) && ! Db2Drivers::is($builder->modelConnectionType());
    }

    /**
     * The builder a keyword search runs on: on Db2 the vector wheres of a semantic search (`vector`, `embedding`
     * and the model's vector field) are dropped, because Scout would compile them as column constraints. Other
     * drivers, and the caller's builder, are left untouched: the filtering is done on a clone.
     *
     * @param  Builder<covariant Model>  $builder
     * @return Builder<covariant Model>
     */
    private function withoutVectorWheres(Builder $builder): Builder
    {
        if (! Db2Drivers::is($builder->modelConnectionType())) {
            return $builder;
        }

        $vector_fields = ['vector', 'embedding', $this->resolveVectorField($builder->model)];
        $copy = clone $builder;
        $copy->wheres = array_filter(
            $builder->wheres,
            static fn (mixed $where, int|string $key): bool => ! in_array(is_array($where) ? ($where['field'] ?? $key) : $key, $vector_fields, true),
            ARRAY_FILTER_USE_BOTH,
        );

        return $copy;
    }
}
