<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\File;

/**
 * The suite runs on SQLite. The version probe of the embeddings migration runs against a mocked
 * connection; the Oracle DDL is read from the migration source.
 */
function embeddingsMigration(): object
{
    return require module_path('Core', 'database/migrations/2024_11_05_233754_create_model_embeddings_table.php');
}

it('adds the oracle vector column only from 23ai, reading the version from the database', function (string $version, bool $expected): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('oracle');
    $connection->shouldReceive('scalar')->once()->with(Mockery::pattern('/product_component_version/'))->andReturn($version);
    $migration = embeddingsMigration();

    $supported = (fn (Connection $connection): bool => $this->supportsOracleVector($connection))->call($migration, $connection);

    expect($supported)->toBe($expected);
})->with([
    '19c' => ['19.0.0.0.0', false],
    '21c' => ['21.0.0.0.0', false],
    '23ai' => ['23.0.0.0.0', true],
    '26ai' => ['23.26.0.0.0', true],
]);

it('never probes for an oracle vector on another driver', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('mysql');
    $connection->shouldNotReceive('scalar');

    $supported = (fn (Connection $connection): bool => $this->supportsOracleVector($connection))->call(embeddingsMigration(), $connection);

    expect($supported)->toBeFalse();
});

it('keeps the oracle vector invisible and in step with the json embedding', function (): void {
    $contents = File::get(module_path('Core', 'database/migrations/2024_11_05_233754_create_model_embeddings_table.php'));

    expect($contents)->toContain('VECTOR INVISIBLE')
        // Not UPDATE OF {$embedding}: Oracle refuses a LOB or a JSON column there (ORA-25006).
        ->and($contents)->toContain('BEFORE INSERT OR UPDATE ON {$wrapped_table}')
        ->and($contents)->toContain('IF INSERTING OR UPDATING({$grammar->quoteString(mb_trim($embedding, \'"\'))}) THEN')
        ->and($contents)->toContain('SELECT TO_VECTOR(JSON_SERIALIZE(:NEW.{$embedding} RETURNING CLOB)) INTO :NEW.{$vector} FROM DUAL;');
});

it('indexes the oracle point through a function of the decimals, with no geometry column', function (): void {
    $contents = File::get(module_path('Core', 'database/migrations/2024_11_30_220000_create_places_table.php'));

    // OCI8 cannot fetch an SDO_GEOMETRY (ORA-00932) and Oracle refuses to hide one (ORA-54041).
    expect($contents)->not->toContain('SDO_GEOMETRY INVISIBLE')
        ->and($contents)->toContain('RETURN MDSYS.SDO_GEOMETRY DETERMINISTIC PARALLEL_ENABLE IS')
        ->and($contents)->toContain('"{$owner}.{$function}(LONGITUDE,LATITUDE)"')
        ->and($contents)->toContain('INDEXTYPE IS MDSYS.SPATIAL_INDEX_V2')
        ->and($contents)->toContain("'DROP FUNCTION %s'");
});
