<?php

declare(strict_types=1);

use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Schema\Blueprint;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Tests\Stubs\Database\PostgresPretendConnection;

/*
 * On PostgreSQL the date indexes are BRIN and the validity indexes lead with `valid_from DESC`. They are commands of
 * the blueprint that adds their columns, so they run after the columns exist wherever the migration runs: in a
 * migration transaction, without one, and inside a test's RefreshDatabase transaction, where an `afterCommit()`
 * callback runs at once.
 */

/**
 * The position of the first statement that contains the needle, in any letter case.
 *
 * @param  list<string>  $sql
 */
function migrate_utils_pgsql_position(array $sql, string $needle): int
{
    foreach ($sql as $position => $statement) {
        if (mb_stripos($statement, $needle) !== false) {
            return $position;
        }
    }

    throw new RuntimeException("No statement contains {$needle}: " . implode("\n", $sql));
}

it('creates the BRIN and validity indexes of an existing table after the columns it adds', function (): void {
    $sql = PostgresPretendConnection::capture(static function (PostgresConnection $connection): void {
        $connection->getSchemaBuilder()->table('widgets', static function (Blueprint $table) use ($connection): void {
            MigrateUtils::timestamps($table, hasSoftDelete: true, hasValidity: true, connection: $connection);
        });
    });

    $add = static fn (string $column): int => migrate_utils_pgsql_position($sql, "alter table \"widgets\" add column \"{$column}\"");

    expect(migrate_utils_pgsql_position($sql, 'create index "widgets_created_at_idx" on "widgets" using brin ("created_at")'))->toBeGreaterThan($add('created_at'))
        ->and(migrate_utils_pgsql_position($sql, 'create index "widgets_valid_from_idx" on "widgets" using brin ("valid_from")'))->toBeGreaterThan($add('valid_from'))
        ->and(migrate_utils_pgsql_position($sql, 'create index "widgets_valid_to_idx" on "widgets" using brin ("valid_to")'))->toBeGreaterThan($add('valid_to'))
        ->and(migrate_utils_pgsql_position($sql, 'create index "widgets_validity_idx" on "widgets" ("valid_from" DESC, "valid_to")'))->toBeGreaterThan($add('valid_to'))
        ->and(migrate_utils_pgsql_position($sql, 'create index "widgets_validity_deleted_idx" on "widgets" ("valid_from" DESC, "valid_to", "is_deleted")'))->toBeGreaterThan($add('is_deleted'));
});

it('creates the BRIN index of a new table after the table', function (): void {
    $sql = PostgresPretendConnection::capture(static function (PostgresConnection $connection): void {
        $connection->getSchemaBuilder()->create('widgets', static function (Blueprint $table) use ($connection): void {
            $table->id();
            MigrateUtils::timestamps($table, connection: $connection);
        });
    });

    expect(migrate_utils_pgsql_position($sql, 'create index "widgets_created_at_idx" on "widgets" using brin ("created_at")'))
        ->toBeGreaterThan(migrate_utils_pgsql_position($sql, 'create table "widgets"'));
});
