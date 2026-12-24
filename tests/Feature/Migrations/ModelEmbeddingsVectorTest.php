<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\ModelEmbedding;

/*
 * From 23ai the embeddings migration gives Oracle an INVISIBLE VECTOR column, `embedding_vector`, that a trigger
 * fills from the JSON `embedding` on insert and on an update of `embedding`. The engines group runs this on Oracle.
 */

uses()->group('engines');

/**
 * The number of dimensions of the stored vector of a row.
 */
function model_embeddings_vector_dimensions(Connection $connection, int $id): int
{
    $grammar = $connection->getQueryGrammar();

    return (int) $connection->scalar(sprintf(
        'SELECT VECTOR_DIMENSION_COUNT(%s) FROM %s WHERE %s = ?',
        $grammar->wrap('embedding_vector'),
        $grammar->wrapTable(CoreTables::ModelEmbeddings->value),
        $grammar->wrap('id'),
    ), [$id]);
}

it('keeps the Oracle vector column in step with the embedding', function (): void {
    $connection = new ModelEmbedding()->getConnection();

    if ($connection->getDriverName() !== 'oracle') {
        $this->markTestSkipped('Only Oracle keeps a native VECTOR copy of the embedding; the other engines store the JSON alone.');
    }

    if (! $connection->getSchemaBuilder()->hasColumn(CoreTables::ModelEmbeddings->value, 'embedding_vector')) {
        $this->markTestSkipped('Oracle has the VECTOR type from 23ai; an older release stores the JSON alone.');
    }

    $table = $connection->table(CoreTables::ModelEmbeddings->value);
    $id = (int) $table->clone()->insertGetId([
        'model_type' => 'probe',
        'model_id' => 1,
        'embedding' => '[1, 2, 3]',
        'model_key' => 'probe:a',
    ]);

    expect(model_embeddings_vector_dimensions($connection, $id))->toBe(3);

    $table->clone()->where('id', $id)->update(['embedding' => '[1, 2, 3, 4]']);

    expect(model_embeddings_vector_dimensions($connection, $id))->toBe(4);

    // An update of another column keeps the vector it has.
    $table->clone()->where('id', $id)->update(['model_key' => 'probe:b']);

    expect(model_embeddings_vector_dimensions($connection, $id))->toBe(4);
});
