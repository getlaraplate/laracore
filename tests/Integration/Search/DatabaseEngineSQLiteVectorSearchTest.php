<?php

declare(strict_types=1);

use App\Models\User;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Casts\WhereClause;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\DTOs\VectorProfile;
use Laraplate\Core\Search\Engines\DatabaseEngine;
use Laraplate\Core\Search\Services\EnsembleSearchService;
use Laraplate\Core\Search\Services\HeuristicReranker;
use Laraplate\Core\Search\Services\ScoutSearchConstraintApplier;
use Laraplate\Core\Tests\Stubs\Search\DatabaseEngineSQLiteVectorSearchUser;
use Laraplate\Core\Tests\Support\FakeVectorProfile;
use Laravel\Scout\Builder as ScoutBuilder;

it('returns the top sqlite vector search matches without changing the result shape', function (): void {
    config()->set('database.default', 'sqlite');

    $now = now();
    $table = CoreTables::ModelEmbeddings->value;

    $insert_embedding = static fn (string $model_type, int $model_id, array $embedding): int => (int) (new ModelEmbedding)->getConnection()->table($table)->insertGetId([
        'model_type' => $model_type,
        'model_id' => $model_id,
        'embedding' => json_encode($embedding, JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $best_match_id = $insert_embedding(ModelEmbedding::class, 10, [1.0, 0.0, 0.0]);
    $second_match_id = $insert_embedding(ModelEmbedding::class, 20, [0.9, 0.1, 0.0]);
    $insert_embedding(ModelEmbedding::class, 30, [0.6, 0.8, 0.0]);
    $insert_embedding(self::class, 40, [1.0, 0.0, 0.0]);

    $builder = new ScoutBuilder(new ModelEmbedding, 'vector:[1,0,0]');
    $builder->limit = 2;

    $method = new ReflectionMethod(DatabaseEngine::class, 'performSQLiteVectorSearch');
    $method->setAccessible(true);

    $results = $method->invoke(new DatabaseEngine, [1.0, 0.0, 0.0], new ModelEmbedding, $builder);

    expect($results)->toHaveCount(2)
        ->and(array_column($results, 'id'))->toBe([$best_match_id, $second_match_id])
        ->and($results[0])->toHaveKeys(['id', 'similarity_score', 'embedding'])
        ->and($results[0]['similarity_score'])->toBeGreaterThan($results[1]['similarity_score'])
        ->and($results[0]['embedding'])->toBe([1.0, 0.0, 0.0]);
});

it('keeps sqlite vector search off full collection map pipelines', function (): void {
    $source = file_get_contents(base_path('Modules/Core/app/Search/Engines/DatabaseEngine.php'));

    expect($source)->not->toContain("->get()\n            ->map(")
        ->and($source)->not->toContain('vectorModels($builder, PHP_INT_MAX)')
        ->and($source)->toContain('->lazy(100)')
        ->and($source)->toContain('filterVectorMatchesByModelConstraints');
});

it('builds the postgresql vector query with pgvector distance bindings without executing it', function (): void {
    $method = new ReflectionMethod(DatabaseEngine::class, 'postgreSQLVectorSearchQuery');
    $method->setAccessible(true);

    FakeVectorProfile::use(new VectorProfile('', 3, 'cosine'));

    $query = $method->invoke(new DatabaseEngine(), [1.0, 0.5, 0.0], new DatabaseEngineSQLiteVectorSearchUser(), [101, 202]);

    expect($query->toSql())->toContain('"embedding"::vector(3) <=> ?::vector AS distance')
        ->and($query->toSql())->toContain('"model_id" in (?, ?)')
        ->and($query->toSql())->toContain('order by "embedding"::vector(3) <=> ?::vector')
        ->and($query->getBindings())->toBe([
            '[1,0.5,0]',
            DatabaseEngineSQLiteVectorSearchUser::class,
            101,
            202,
            '[1,0.5,0]',
        ]);
});

it('builds the mysql vector query with json table cosine scoring without executing it', function (): void {
    $method = new ReflectionMethod(DatabaseEngine::class, 'mySQLVectorSearchQuery');
    $method->setAccessible(true);

    $query = $method->invoke(new DatabaseEngine(), [1.0, 0.5, 0.0], new DatabaseEngineSQLiteVectorSearchUser(), [101, 202]);

    expect($query->toSql())->toContain('CASE WHEN JSON_LENGTH(embedding) = ?')
        ->and($query->toSql())->toContain("JSON_TABLE(?, '$[*]' COLUMNS (ordinal FOR ORDINALITY")
        ->and($query->toSql())->toContain('ON b.ordinal = a.ordinal')
        ->and($query->toSql())->toContain('AS similarity_score')
        ->and($query->toSql())->toContain('"model_id" in (?, ?)')
        ->and($query->toSql())->toContain('having "similarity_score" > ?')
        ->and($query->toSql())->toContain('order by "similarity_score" desc')
        ->and($query->getBindings())->toBe([
            3,
            '[1,0.5,0]',
            DatabaseEngineSQLiteVectorSearchUser::class,
            101,
            202,
            0.7,
        ]);
});

it('prefilters sqlite vector candidates from keyword constraints before scoring', function (): void {
    config()->set('database.default', 'sqlite');

    $matched = User::factory()->create([
        'username' => 'prefilter_alpha_' . uniqid(),
        'email' => 'prefilter_alpha_' . uniqid() . '@example.test',
    ]);
    $vector_only = User::factory()->create([
        'username' => 'prefilter_vector_' . uniqid(),
        'email' => 'prefilter_vector_' . uniqid() . '@example.test',
    ]);
    $now = now();
    $table = CoreTables::ModelEmbeddings->value;

    $insert_embedding = static fn (int $model_id): int => (int) (new ModelEmbedding)->getConnection()->table($table)->insertGetId([
        'model_type' => DatabaseEngineSQLiteVectorSearchUser::class,
        'model_id' => $model_id,
        'embedding' => json_encode([1.0, 0.0, 0.0], JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $insert_embedding((int) $matched->getKey());
    $insert_embedding((int) $vector_only->getKey());

    $builder = new ScoutBuilder(new DatabaseEngineSQLiteVectorSearchUser(), 'prefilter_alpha');
    $builder->where('vector', [1.0, 0.0, 0.0]);

    $method = new ReflectionMethod(DatabaseEngine::class, 'performSQLiteVectorSearch');
    $method->setAccessible(true);

    $results = $method->invoke(new DatabaseEngine(), [1.0, 0.0, 0.0], new DatabaseEngineSQLiteVectorSearchUser(), $builder);

    expect(array_column($results, 'model_id'))->toBe([$matched->getKey()]);
});

it('paginates sqlite vector search as matching models ordered by similarity', function (): void {
    config()->set('database.default', 'sqlite');

    $best = User::factory()->create(['username' => 'vector_best_' . uniqid()]);
    $second = User::factory()->create(['username' => 'vector_second_' . uniqid()]);
    $low = User::factory()->create(['username' => 'vector_low_' . uniqid()]);
    $other = User::factory()->create(['username' => 'vector_other_' . uniqid()]);
    $now = now();
    $table = CoreTables::ModelEmbeddings->value;

    $insert_embedding = static fn (string $model_type, int $model_id, array $embedding): int => (int) (new ModelEmbedding)->getConnection()->table($table)->insertGetId([
        'model_type' => $model_type,
        'model_id' => $model_id,
        'embedding' => json_encode($embedding, JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $insert_embedding(User::class, (int) $best->getKey(), [1.0, 0.0, 0.0]);
    $insert_embedding(User::class, (int) $second->getKey(), [0.9, 0.1, 0.0]);
    $insert_embedding(User::class, (int) $low->getKey(), [0.6, 0.8, 0.0]);
    $insert_embedding(ModelEmbedding::class, (int) $other->getKey(), [1.0, 0.0, 0.0]);

    $builder = new ScoutBuilder(new User(), '*');
    $builder->where('vector', [1.0, 0.0, 0.0]);

    $paginator = (new DatabaseEngine())->paginateUsingDatabase($builder, 2, 'page', 1);
    $models = $paginator->getCollection();
    $second_page = (new DatabaseEngine())->paginateUsingDatabase($builder, 1, 'page', 2);

    expect($paginator->total())->toBe(2)
        ->and($models)->toHaveCount(2)
        ->and($models->pluck('id')->map(fn ($id) => (int) $id)->all())->toBe([(int) $best->getKey(), (int) $second->getKey()])
        ->and((float) $models->first()?->getAttribute('_score'))->toBeGreaterThan((float) $models->last()?->getAttribute('_score'))
        ->and($second_page->total())->toBe(2)
        ->and($second_page->getCollection())->toHaveCount(1)
        ->and((int) $second_page->getCollection()->first()?->getKey())->toBe((int) $second->getKey());
});

it('applies keyword constraints when sqlite vector search is used as a hybrid database search', function (): void {
    config()->set('database.default', 'sqlite');

    $matched = User::factory()->create([
        'username' => 'hybrid_alpha_' . uniqid(),
        'email' => 'alpha_' . uniqid() . '@example.test',
    ]);
    $vector_only = User::factory()->create([
        'username' => 'vector_only_' . uniqid(),
        'email' => 'vector_' . uniqid() . '@example.test',
    ]);
    $low_keyword_match = User::factory()->create([
        'username' => 'hybrid_alpha_low_' . uniqid(),
        'email' => 'low_' . uniqid() . '@example.test',
    ]);
    $now = now();
    $table = CoreTables::ModelEmbeddings->value;

    $insert_embedding = static fn (string $model_type, int $model_id, array $embedding): int => (int) (new ModelEmbedding)->getConnection()->table($table)->insertGetId([
        'model_type' => $model_type,
        'model_id' => $model_id,
        'embedding' => json_encode($embedding, JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $insert_embedding(DatabaseEngineSQLiteVectorSearchUser::class, (int) $matched->getKey(), [1.0, 0.0, 0.0]);
    $insert_embedding(DatabaseEngineSQLiteVectorSearchUser::class, (int) $vector_only->getKey(), [1.0, 0.0, 0.0]);
    $insert_embedding(DatabaseEngineSQLiteVectorSearchUser::class, (int) $low_keyword_match->getKey(), [0.6, 0.8, 0.0]);

    $builder = new ScoutBuilder(new DatabaseEngineSQLiteVectorSearchUser(), 'hybrid_alpha');
    $builder->where('vector', [1.0, 0.0, 0.0]);

    $paginator = (new DatabaseEngine())->paginateUsingDatabase($builder, 10, 'page', 1);
    $models = $paginator->getCollection();

    expect($paginator->total())->toBe(1)
        ->and($models)->toHaveCount(1)
        ->and($models->first()?->getKey())->toBe($matched->getKey())
        ->and($models->first()?->getAttribute('_score'))->toBeGreaterThan(0.99);
});

it('applies advanced range and or filters before sqlite vector pagination', function (): void {
    config()->set('database.default', 'sqlite');

    $best = User::factory()->create([
        'username' => 'advanced_filter_best_' . uniqid(),
        'email' => 'advanced_best_' . uniqid() . '@example.test',
    ]);
    $second = User::factory()->create([
        'username' => 'advanced_filter_second_' . uniqid(),
        'email' => 'advanced_second_' . uniqid() . '@example.test',
    ]);
    $outside_or = User::factory()->create([
        'username' => 'advanced_filter_outside_' . uniqid(),
        'email' => 'advanced_outside_' . uniqid() . '@example.test',
    ]);
    $now = now();
    $table = CoreTables::ModelEmbeddings->value;

    $insert_embedding = static fn (int $model_id, array $embedding): int => (int) (new ModelEmbedding)->getConnection()->table($table)->insertGetId([
        'model_type' => DatabaseEngineSQLiteVectorSearchUser::class,
        'model_id' => $model_id,
        'embedding' => json_encode($embedding, JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $insert_embedding((int) $best->getKey(), [1.0, 0.0, 0.0]);
    $insert_embedding((int) $second->getKey(), [0.95, 0.05, 0.0]);
    $insert_embedding((int) $outside_or->getKey(), [1.0, 0.0, 0.0]);

    $builder = new ScoutBuilder(new DatabaseEngineSQLiteVectorSearchUser(), '*');
    $builder->where('vector', [1.0, 0.0, 0.0]);

    (new ScoutSearchConstraintApplier())->apply(
        builder: $builder,
        model: new DatabaseEngineSQLiteVectorSearchUser(),
        filters: new FiltersGroup([
            new Filter('id', $second->getKey(), FilterOperator::GreatEquals),
            new FiltersGroup([
                new Filter('username', $best->username, FilterOperator::Equals),
                new Filter('username', $second->username, FilterOperator::Equals),
            ], WhereClause::Or),
        ]),
    );

    $paginator = (new DatabaseEngine())->paginateUsingDatabase($builder, 10, 'page', 1);

    expect($paginator->total())->toBe(1)
        ->and($paginator->getCollection()->pluck('id')->all())->toBe([$second->getKey()]);
});

it('executes keyword vector and hybrid strategies through the database engine ensemble path', function (): void {
    config()->set('database.default', 'sqlite');

    $matched = User::factory()->create([
        'username' => 'ensemble_alpha_' . uniqid(),
        'email' => 'ensemble_alpha_' . uniqid() . '@example.test',
    ]);
    $keyword_only = User::factory()->create([
        'username' => 'ensemble_alpha_keyword_' . uniqid(),
        'email' => 'ensemble_keyword_' . uniqid() . '@example.test',
    ]);
    $vector_only = User::factory()->create([
        'username' => 'ensemble_vector_' . uniqid(),
        'email' => 'ensemble_vector_' . uniqid() . '@example.test',
    ]);
    $now = now();
    $table = CoreTables::ModelEmbeddings->value;

    $insert_embedding = static fn (string $model_type, int $model_id, array $embedding): int => (int) (new ModelEmbedding)->getConnection()->table($table)->insertGetId([
        'model_type' => $model_type,
        'model_id' => $model_id,
        'embedding' => json_encode($embedding, JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $insert_embedding(DatabaseEngineSQLiteVectorSearchUser::class, (int) $matched->getKey(), [1.0, 0.0, 0.0]);
    $insert_embedding(DatabaseEngineSQLiteVectorSearchUser::class, (int) $keyword_only->getKey(), [0.6, 0.8, 0.0]);
    $insert_embedding(DatabaseEngineSQLiteVectorSearchUser::class, (int) $vector_only->getKey(), [1.0, 0.0, 0.0]);

    $result = (new EnsembleSearchService(new HeuristicReranker()))->search(
        model: new DatabaseEngineSQLiteVectorSearchUser(),
        query: 'ensemble_alpha',
        plan: [
            'retrieval' => [
                'use_fulltext' => true,
                'use_vector' => true,
            ],
            'ensemble' => [],
            'ranking' => ['use_reranker' => false],
        ],
        vector: [1.0, 0.0, 0.0],
        page: 1,
        perPage: 10,
    );

    $hit_ids = array_column($result->hits, 'id');

    expect($result->meta['strategies'])->toBe(['keyword', 'vector', 'hybrid'])
        ->and($result->meta['strategies_executed'])->toBe(3)
        ->and($result->hits)->not->toBeEmpty()
        ->and($hit_ids)->toContain((string) $matched->getKey())
        ->and($hit_ids)->toContain((string) $keyword_only->getKey())
        ->and($hit_ids)->toContain((string) $vector_only->getKey())
        ->and($result->hits[0])->toHaveKeys(['id', 'score', 'raw_score', 'score_details', 'source'])
        ->and($result->hits[0]['score'])->toBeFloat()
        ->and($result->hits[0]['score_details'])->toHaveKeys(['normalized_score', 'strategies']);
});

it('passes the vector candidates as a subquery instead of a bound id list', function (): void {
    config()->set('database.default', 'sqlite');

    $now = now();
    $connection = (new ModelEmbedding)->getConnection();
    $table = CoreTables::ModelEmbeddings->value;
    $template = User::factory()->make(['username' => 'bulkvec_template', 'email' => 'bulkvec_template@example.test']);

    $user_ids = [];

    foreach (range(1, 2000) as $index) {
        $user_ids[] = (int) (new User)->getConnection()->table('users')->insertGetId([
            ...$template->getAttributes(),
            'username' => sprintf('bulkvec_%04d', $index),
            'email' => sprintf('bulkvec_%04d@example.test', $index),
        ]);
    }

    $excluded_id = (int) (new User)->getConnection()->table('users')->insertGetId([
        ...$template->getAttributes(),
        'username' => 'unrelated_best',
        'email' => 'unrelated_best@example.test',
    ]);

    foreach (array_chunk($user_ids, 100, true) as $chunk) {
        $connection->table($table)->insert(array_map(
            static fn (int $id, int $position): array => [
                'model_type' => DatabaseEngineSQLiteVectorSearchUser::class,
                'model_id' => $id,
                'embedding' => json_encode([1.0, (1999 - $position) / 4000, 0.0], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $chunk,
            array_keys($chunk),
        ));
    }

    $connection->table($table)->insert([
        'model_type' => DatabaseEngineSQLiteVectorSearchUser::class,
        'model_id' => $excluded_id,
        'embedding' => json_encode([1.0, 0.0, 0.0], JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $builder = new ScoutBuilder(new DatabaseEngineSQLiteVectorSearchUser(), 'bulkvec_');
    $builder->where('vector', [1.0, 0.0, 0.0]);

    $method = new ReflectionMethod(DatabaseEngine::class, 'performSQLiteVectorSearch');
    $method->setAccessible(true);

    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $results = $method->invoke(new DatabaseEngine(), [1.0, 0.0, 0.0], new DatabaseEngineSQLiteVectorSearchUser(), $builder, 5);
    $log = $connection->getQueryLog();
    $connection->disableQueryLog();

    $max_bindings = max(array_map(static fn (array $entry): int => count($entry['bindings']), $log));
    $returned = array_column($results, 'model_id');

    $candidate_statements = array_filter($log, static fn (array $entry): bool => str_contains($entry['query'], 'vector_candidates'));

    expect($max_bindings)->toBeLessThanOrEqual(50)
        ->and($candidate_statements)->not->toBeEmpty()
        ->and($returned)->not->toContain($excluded_id)
        ->and($returned)->toHaveCount(5)
        ->and(array_map(static fn (int $id): int => array_search($id, $user_ids, true), $returned))->toBe([1999, 1998, 1997, 1996, 1995]);
});

it('embeds a candidate subquery in the pgsql and mysql vector queries without a bound id list', function (string $helper): void {
    FakeVectorProfile::use(new VectorProfile('', 3, 'cosine'));

    $method = new ReflectionMethod(DatabaseEngine::class, $helper);
    $method->setAccessible(true);
    $candidates = (new User)->getConnection()->query()->fromSub(
        (new User)->getConnection()->table('users')->select('id')->limit(10),
        'vector_candidates',
    )->select('id');

    $query = $method->invoke(new DatabaseEngine(), [1.0, 0.5, 0.0], new DatabaseEngineSQLiteVectorSearchUser(), $candidates);

    expect($query->toSql())->toContain('"model_id" in (select "id" from (select "id" from "users" limit 10) as "vector_candidates")');
})->with(['postgreSQLVectorSearchQuery', 'mySQLVectorSearchQuery']);

it('filters the mysql vector query on the model key of the serving profile', function (): void {
    FakeVectorProfile::use(new VectorProfile('prov:serving', 3, 'cosine'));
    $method = new ReflectionMethod(DatabaseEngine::class, 'mySQLVectorSearchQuery');

    $query = $method->invoke(new DatabaseEngine(), [1.0, 0.5, 0.0], new DatabaseEngineSQLiteVectorSearchUser(), [101]);

    expect($query->toSql())->toContain('"model_key" = ?')
        ->and($query->getBindings())->toContain('prov:serving');
});

it('scores on sqlite only the rows of the model key of the serving profile', function (): void {
    config()->set('database.default', 'sqlite');
    FakeVectorProfile::use(new VectorProfile('prov:serving', 3, 'cosine'));

    $now = now();
    $table = CoreTables::ModelEmbeddings->value;
    $insert = static fn (int $model_id, ?string $model_key): int => (int) (new ModelEmbedding)->getConnection()->table($table)->insertGetId([
        'model_type' => ModelEmbedding::class,
        'model_id' => $model_id,
        'model_key' => $model_key,
        'embedding' => json_encode([1.0, 0.0, 0.0], JSON_THROW_ON_ERROR),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    $serving = $insert(10, 'prov:serving');
    $insert(20, 'prov:retired');
    $insert(30, null);

    $builder = new ScoutBuilder(new ModelEmbedding, 'vector:[1,0,0]');
    $builder->limit = 10;

    $method = new ReflectionMethod(DatabaseEngine::class, 'performSQLiteVectorSearch');
    $results = $method->invoke(new DatabaseEngine, [1.0, 0.0, 0.0], new ModelEmbedding, $builder);

    expect(array_column($results, 'id'))->toBe([$serving]);
});
