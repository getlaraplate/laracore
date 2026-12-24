<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Laraplate\Core\Search\DTOs\TextMatchOptions;
use Laraplate\Core\Search\Services\DatabaseTextMatchCompiler;
use Laraplate\Core\Search\Support\OracleTextIndexes;

/**
 * The Oracle Text path of the database search, read as SQL: the suite runs on SQLite. Its behaviour on a
 * real Oracle 26ai (typo matches through FUZZY) is recorded in the search docs.
 */
function oracleTextCompile(string $query, array $options = [], bool $indexed = true): array
{
    return (new DatabaseTextMatchCompiler())->compile('oracle', '"PLACES"."CITY"', $query, TextMatchOptions::fromArray($options), $indexed);
}

it('adds an Oracle Text fuzzy match next to the portable one on an indexed column', function (): void {
    $compiled = oracleTextCompile('milnao');

    expect($compiled['sql'])->toBe('(LOWER("PLACES"."CITY") LIKE LOWER(?) OR CONTAINS("PLACES"."CITY", ?) > 0)')
        ->and($compiled['bindings'])->toBe(['milnao%', 'fuzzy({milnao}, 60, 100, weight)'])
        ->and($compiled['degraded'])->toBeFalse();
});

it('fuzzes only the words long enough for a typo and joins them with the operator', function (): void {
    expect(oracleTextCompile('Porta di Milano')['bindings'][1])->toBe('fuzzy({porta}, 60, 100, weight) and {di} and fuzzy({milano}, 60, 100, weight)')
        ->and(oracleTextCompile('porta milano', ['operator' => 'or'])['bindings'][1])->toBe('fuzzy({porta}, 60, 100, weight) or fuzzy({milano}, 60, 100, weight)');
});

it('maps the similarity threshold to the fuzzy score within the Oracle range', function (float $threshold, int $score): void {
    expect(oracleTextCompile('milano', ['similarity_threshold' => $threshold])['bindings'][1])->toBe("fuzzy({milano}, {$score}, 100, weight)");
})->with([[0.7, 70], [0.95, 80], [0.0, 1]]);

it('keeps letters and digits only, inside braces, so operators and reserved words are literal', function (): void {
    expect(oracleTextCompile('near & {torino}; 2024')['bindings'][1])->toBe('fuzzy({near}, 60, 100, weight) and fuzzy({torino}, 60, 100, weight) and fuzzy({2024}, 60, 100, weight)');
});

it('stays portable and degraded on a column without an Oracle Text index', function (): void {
    $compiled = oracleTextCompile('milnao', indexed: false);

    expect($compiled['sql'])->toBe('LOWER("PLACES"."CITY") LIKE LOWER(?)')
        ->and($compiled['degraded'])->toBeTrue();
});

it('stays portable when no typo tolerance applies or no word is left', function (string $query, array $options): void {
    expect(oracleTextCompile($query, $options)['sql'])->toBe('LOWER("PLACES"."CITY") LIKE LOWER(?)');
})->with([
    'too short' => ['mil', []],
    'typos off' => ['milnao', ['typo_tolerance' => false]],
    'punctuation only' => ['----', ['minimum_term_length' => 1]],
]);

it('reads the Oracle Text columns of a table once and flushes them', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getName')->andReturn('oracle');
    $connection->shouldReceive('getTablePrefix')->andReturn('app_');
    $connection->shouldReceive('select')
        ->twice()
        ->with(Mockery::pattern("/ityp_name = 'CONTEXT'/"), ['APP_CORE_PLACES'])
        ->andReturn([(object) ['column_name' => 'CITY'], (object) ['column_name' => 'ADDRESS']]);
    $indexes = new OracleTextIndexes();

    expect($indexes->columns($connection, 'core_places'))->toBe(['city', 'address'])
        ->and($indexes->columns($connection, 'core_places'))->toBe(['city', 'address']);

    $indexes->flush();
    $indexes->columns($connection, 'core_places');
});
