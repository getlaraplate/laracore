<?php

declare(strict_types=1);

use Laraplate\Core\Enums\CoreTables;

/*
 * yajra/laravel-oci8 names the sequence and the trigger of an auto-incrementing key `{table}_{column}_seq` and
 * `{table}_{column}_trg`, cut to the connection's `max_name_len`. With Oracle's old limit of 30, a table name of 28
 * characters or more gives the two the same name, or the name of the table, and the migration fails with ORA-00955;
 * the tables of the other modules are longer than 30. Oracle accepts 128 characters from 12.2.
 */

/**
 * The shortest identifier length that names every object of the key of each Core table apart.
 */
function oracle_identifier_length_needed(): int
{
    return max(array_map(static fn (CoreTables $table): int => mb_strlen($table->value), CoreTables::cases())) + mb_strlen('_id_seq');
}

it('lets the Oracle connection Core declares name the key objects of every Core table apart', function (): void {
    /** @var array{connections: array{oracle: array{max_name_len: int|string}}} $declared */
    $declared = require dirname(__DIR__, 3) . '/config/database.php';

    expect((int) $declared['connections']['oracle']['max_name_len'])->toBeGreaterThanOrEqual(oracle_identifier_length_needed());
});

it('lets the Oracle connection of the application name the key objects of every Core table apart', function (): void {
    expect((int) config('database.connections.oracle.max_name_len'))->toBeGreaterThanOrEqual(oracle_identifier_length_needed());
});
