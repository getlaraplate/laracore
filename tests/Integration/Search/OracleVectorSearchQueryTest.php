<?php

declare(strict_types=1);

use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Search\DTOs\VectorProfile;
use Laraplate\Core\Search\Engines\DatabaseEngine;
use Laraplate\Core\Tests\Support\FakeVectorProfile;

/**
 * The Oracle vector search of the database engine, read as SQL: the suite runs on SQLite. Its behaviour on
 * a real Oracle 26ai (vectors of three lengths in one table) is recorded in the search docs.
 */
function oracleVectorQuery(array $vector): Illuminate\Database\Eloquent\Builder
{
    $method = new ReflectionMethod(DatabaseEngine::class, 'oracleVectorSearchQuery');

    return $method->invoke(app(DatabaseEngine::class), $vector, new ModelEmbedding, [1, 2]);
}

it('scores the cosine in SQL and skips rows of another length', function (): void {
    FakeVectorProfile::use(new VectorProfile('prov:model-a', 3, 'cosine'));

    $query = oracleVectorQuery([0.1, 0.2, 0.3]);
    $sql = $query->toSql();

    expect($sql)->toContain('1 - CASE WHEN VECTOR_DIMENSION_COUNT("embedding_vector") = ? THEN VECTOR_DISTANCE("embedding_vector", TO_VECTOR(?), COSINE) END')
        ->toContain('"model_key" = ?')
        ->toContain('"similarity_score" > ?')
        ->toContain('order by "similarity_score" desc')
        ->and($query->getBindings())->toContain(3, '[0.1,0.2,0.3]', 'prov:model-a', 0.7);
});

it('binds a long query vector as one parameter', function (): void {
    FakeVectorProfile::none();
    $vector = array_map(static fn (int $i): float => round(sin($i) / 3, 8), range(1, 3072));

    $query = oracleVectorQuery($vector);

    // yajra/laravel-oci8 sends a string over 3999 characters as a CLOB: the 35 KB of a 3072-dimension vector bind as one.
    expect(mb_substr_count($query->toSql(), 'TO_VECTOR(?)'))->toBe(1)
        ->and(array_slice($query->getBindings(), 0, 2))->toBe([3072, json_encode($vector, JSON_THROW_ON_ERROR)])
        ->and($query->toSql())->not->toContain('"model_key"');
});

it('applies the profile floor instead of the built-in cut', function (): void {
    FakeVectorProfile::use(new VectorProfile('prov:model-a', 3, 'cosine', minSimilarity: 0.82));

    $query = oracleVectorQuery([0.1, 0.2, 0.3]);

    expect($query->toSql())->toContain('"similarity_score" >= ?')
        ->and($query->getBindings())->toContain(0.82)
        ->and($query->getBindings())->not->toContain(0.7);
});
