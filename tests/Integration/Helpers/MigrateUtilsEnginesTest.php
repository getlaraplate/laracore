<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Support\Db2Drivers;

/*
 * The soft delete columns and the live unique index MigrateUtils builds, on the database the suite runs on. Each
 * engine gets its own SQL; the engines group runs these on every database Core configures.
 */

uses()->group('engines');

function migrate_utils_engines_table(): string
{
    return 'migrate_utils_engines_widgets';
}

function migrate_utils_engines_connection(): Connection
{
    return DB::connection();
}

/**
 * Insert one row. On PostgreSQL in a savepoint, so that a refused insert leaves the test transaction usable. On MySQL,
 * MariaDB and Oracle the DDL of the test has already committed the test transaction, so there is none to set one in.
 *
 * @param  array<string, mixed>  $row
 */
function migrate_utils_engines_insert(array $row): void
{
    $connection = migrate_utils_engines_connection();
    $insert = static fn (): bool => $connection->table(migrate_utils_engines_table())->insert($row);

    $connection->getDriverName() === 'pgsql' ? $connection->transaction($insert) : $insert();
}

/**
 * @return array<string, bool>
 */
function migrate_utils_engines_deleted_flags(): array
{
    return migrate_utils_engines_connection()->table(migrate_utils_engines_table())->orderBy('code')->pluck('is_deleted', 'code')
        ->map(static fn (mixed $flag): bool => (bool) (int) $flag)->all();
}

/*
 * On Db2 the table is created in a transaction, as a migration creates it: MigrateUtils adds the is_deleted triggers
 * after the commit, and without a transaction of its own that is at once, before the blueprint creates the table.
 */
beforeEach(function (): void {
    Schema::dropIfExists(migrate_utils_engines_table());
    $create = static function (): void {
        Schema::create(migrate_utils_engines_table(), static function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            MigrateUtils::timestamps($table, hasSoftDelete: true);
        });
    };

    $connection = migrate_utils_engines_connection();

    Db2Drivers::is($connection->getDriverName()) ? $connection->transaction($create) : $create();
});

// MySQL, MariaDB and Oracle commit the table with the DDL, so the test transaction does not take it away.
afterEach(function (): void {
    Schema::dropIfExists(migrate_utils_engines_table());
});

it('derives is_deleted from deleted_at on the database it runs on', function (): void {
    migrate_utils_engines_insert(['code' => 'live']);
    migrate_utils_engines_insert(['code' => 'gone', 'deleted_at' => '2026-01-01 00:00:00']);

    expect(migrate_utils_engines_deleted_flags())->toBe(['gone' => true, 'live' => false]);

    migrate_utils_engines_connection()->table(migrate_utils_engines_table())->where('code', 'live')->update(['deleted_at' => '2026-02-01 00:00:00']);
    migrate_utils_engines_connection()->table(migrate_utils_engines_table())->where('code', 'gone')->update(['deleted_at' => null]);

    expect(migrate_utils_engines_deleted_flags())->toBe(['gone' => false, 'live' => true]);
});

it('keeps a unique key over the live rows only, on the database it runs on', function (): void {
    MigrateUtils::liveUniqueIndex(migrate_utils_engines_table(), ['code'], migrate_utils_engines_table() . '_live_UN', migrate_utils_engines_connection());

    migrate_utils_engines_insert(['code' => 'a']);

    expect(fn () => migrate_utils_engines_insert(['code' => 'a']))->toThrow(QueryException::class);

    migrate_utils_engines_connection()->table(migrate_utils_engines_table())->where('code', 'a')->update(['deleted_at' => '2026-01-01 00:00:00']);
    migrate_utils_engines_insert(['code' => 'a']);
    migrate_utils_engines_insert(['code' => 'a', 'deleted_at' => '2026-01-02 00:00:00']);

    expect(migrate_utils_engines_connection()->table(migrate_utils_engines_table())->where('code', 'a')->count())->toBe(3)
        ->and(migrate_utils_engines_connection()->table(migrate_utils_engines_table())->where('code', 'a')->whereNull('deleted_at')->count())->toBe(1);
});
