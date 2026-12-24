<?php

declare(strict_types=1);

use Easi\DB2\Database\DB2Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Tests\Stubs\Database\Db2PretendConnection;

/**
 * @param  list<string>  $statements
 * @return list<string>
 */
function db2_statements_matching(array $statements, string $needle): array
{
    return array_values(array_filter($statements, static fn (string $sql): bool => str_contains($sql, $needle)));
}

it('maintains is_deleted with a trigger on Db2', function (): void {
    $sql = Db2PretendConnection::capture(function (): void {
        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            MigrateUtils::timestamps($table, hasSoftDelete: true);
        });
    });

    $joined = implode("\n", $sql);

    expect($joined)->toContain('is_deleted smallint constraint boolean_widgets_is_deleted check(is_deleted in(0, 1))  not null default 0')
        ->and($joined)->not->toContain('generated always');

    $triggers = db2_statements_matching($sql, 'TRIGGER');

    expect($triggers)->toHaveCount(2)
        ->and(preg_replace('/\s+/', ' ', mb_trim($triggers[0])))->toBe(
            'CREATE OR REPLACE TRIGGER widgets_is_deleted_insert_trigger NO CASCADE BEFORE INSERT ON widgets REFERENCING NEW AS N FOR EACH ROW SET N.is_deleted = CASE WHEN N.deleted_at IS NULL THEN 0 ELSE 1 END',
        )
        ->and(preg_replace('/\s+/', ' ', mb_trim($triggers[1])))->toBe(
            'CREATE OR REPLACE TRIGGER widgets_is_deleted_update_trigger NO CASCADE BEFORE UPDATE ON widgets REFERENCING NEW AS N FOR EACH ROW SET N.is_deleted = CASE WHEN N.deleted_at IS NULL THEN 0 ELSE 1 END',
        )
        ->and(implode("\n", $triggers))->not->toContain('INSERT OR UPDATE')
        ->and(db2_statements_matching($sql, 'widgets_is_deleted_idx'))->not->toBeEmpty();
});

it('maintains is_deleted on Db2 LUW with a BEFORE update trigger that fires on deleted_at alone', function (): void {
    $sql = Db2PretendConnection::capture(function (): void {
        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            MigrateUtils::timestamps($table, hasSoftDelete: true);
        });
    }, 'db2_expressc_odbc');

    $triggers = db2_statements_matching($sql, 'TRIGGER');
    $derived = 'CASE WHEN N.deleted_at IS NULL THEN 0 ELSE 1 END';

    expect($triggers)->toHaveCount(2)
        ->and(preg_replace('/\s+/', ' ', mb_trim($triggers[0])))->toBe(
            'CREATE OR REPLACE TRIGGER widgets_is_deleted_insert_trigger NO CASCADE BEFORE INSERT ON widgets REFERENCING NEW AS N FOR EACH ROW '
            . "SET N.is_deleted = {$derived}",
        )
        ->and(preg_replace('/\s+/', ' ', mb_trim($triggers[1])))->toBe(
            'CREATE OR REPLACE TRIGGER widgets_is_deleted_update_trigger NO CASCADE BEFORE UPDATE OF deleted_at ON widgets REFERENCING NEW AS N FOR EACH ROW '
            . "SET N.is_deleted = {$derived}",
        )
        ->and(implode("\n", $triggers))->not->toContain('AFTER');
});

it('keeps the live_key triggers BEFORE on Db2 LUW beside the is_deleted triggers', function (): void {
    $sql = Db2PretendConnection::capture(function (): void {
        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            $table->string('code');
            MigrateUtils::timestamps($table, hasSoftDelete: true);
        });
        MigrateUtils::liveUniqueIndex('widgets', ['code'], 'widgets_live_unique', DB::connection());
    }, 'db2_expressc_odbc');

    expect(db2_statements_matching($sql, 'widgets_live_key_insert_trigger NO CASCADE BEFORE INSERT'))->toHaveCount(1)
        ->and(db2_statements_matching($sql, 'widgets_live_key_update_trigger NO CASCADE BEFORE UPDATE'))->toHaveCount(1)
        ->and(db2_statements_matching($sql, 'widgets_is_deleted_update_trigger NO CASCADE BEFORE UPDATE OF deleted_at'))->toHaveCount(1);
});

it('drops the is_deleted trigger with the column on Db2', function (): void {
    $sql = Db2PretendConnection::capture(function (): void {
        Schema::table('widgets', function (Blueprint $table): void {
            MigrateUtils::dropTimestamps($table, hasCreateUpdate: false, hasSoftDelete: true);
        });
    });

    expect($sql)->toContain('DROP TRIGGER widgets_is_deleted_insert_trigger')
        ->and($sql)->toContain('DROP TRIGGER widgets_is_deleted_update_trigger');
});

it('builds a live unique index on Db2 from a live_key column and a plain unique index', function (string $driver): void {
    $sql = Db2PretendConnection::capture(function (): void {
        MigrateUtils::liveUniqueIndex('widgets', ['code', 'tenant_id'], 'widgets_live_unique', DB::connection());
    }, $driver);

    $joined = implode("\n", $sql);

    expect($joined)->toContain('live_key bigint not null default 0')
        ->and($joined)->not->toContain('is_live')
        ->and($joined)->not->toContain('generated always')
        ->and($joined)->not->toContain('WHERE NOT NULL')
        ->and($joined)->not->toContain('EXCLUDE NULL KEYS')
        ->and($joined)->not->toContain('INSERT OR UPDATE');

    $triggers = db2_statements_matching($sql, 'TRIGGER');

    expect($triggers)->toHaveCount(2)
        ->and(preg_replace('/\s+/', ' ', mb_trim($triggers[0])))->toBe(
            'CREATE OR REPLACE TRIGGER widgets_live_key_insert_trigger NO CASCADE BEFORE INSERT ON widgets REFERENCING NEW AS N FOR EACH ROW SET N.live_key = CASE WHEN N.deleted_at IS NULL THEN 0 ELSE N."ID" END',
        )
        ->and(preg_replace('/\s+/', ' ', mb_trim($triggers[1])))->toBe(
            'CREATE OR REPLACE TRIGGER widgets_live_key_update_trigger NO CASCADE BEFORE UPDATE ON widgets REFERENCING NEW AS N FOR EACH ROW SET N.live_key = CASE WHEN N.deleted_at IS NULL THEN 0 ELSE N."ID" END',
        )
        ->and($triggers[0])->toContain('THEN 0 ELSE N."ID" END')
        ->and($sql)->toContain('CREATE UNIQUE INDEX widgets_live_unique ON widgets (code, tenant_id, live_key)');
})->with(['db2_ibmi_odbc', 'db2_expressc_odbc']);

it('adds no full-text or fuzzy index on Db2', function (): void {
    $sql = Db2PretendConnection::capture(function (): void {
        MigrateUtils::fuzzyIndex('widgets', 'name', connection: DB::connection());
        MigrateUtils::fullTextIndex('widgets', ['name', 'body'], connection: DB::connection());
        MigrateUtils::dropFuzzyIndex('widgets', 'name', connection: DB::connection());
        MigrateUtils::dropFullTextIndex('widgets', ['name', 'body'], connection: DB::connection());
    });

    expect($sql)->toBe([]);
});

it('allows 128 characters in a Db2 index name', function (): void {
    $method = new ReflectionMethod(MigrateUtils::class, 'searchIndexName');
    $connection = Db2PretendConnection::make();
    $long = str_repeat('a', 100);

    $name = $method->invoke(null, $long, ['b'], 'fuzzy', $connection);
    $over = $method->invoke(null, str_repeat('a', 130), ['b'], 'fuzzy', $connection);

    expect($name)->toBe($long . '_b_fuzzy_idx')
        ->and(mb_strlen($name))->toBeGreaterThan(64)
        ->and(mb_strlen($over))->toBe(128);
});

it('defers afterCommit callbacks to the end of a captured migration, as a transaction does', function (): void {
    $deferred = Db2PretendConnection::captureMigration(static function (): void {
        DB::afterCommit(static fn (): bool => DB::statement('select 2 from sysibm.sysdummy1'));
        DB::statement('select 1 from sysibm.sysdummy1');
    });
    $immediate = Db2PretendConnection::capture(static function (): void {
        DB::afterCommit(static fn (): bool => DB::statement('select 2 from sysibm.sysdummy1'));
        DB::statement('select 1 from sysibm.sysdummy1');
    });

    expect($deferred)->toBe(['select 1 from sysibm.sysdummy1', 'select 2 from sysibm.sysdummy1'])
        ->and($immediate)->toBe(['select 2 from sysibm.sysdummy1', 'select 1 from sysibm.sysdummy1'])
        ->and(DB::connection()->transactionLevel())->toBeLessThan(2);
});

/*
 * The triggers and the validity indexes are commands of the blueprint, so they run in its order, inside a migration
 * transaction or without one: an afterCommit() callback would move them before the table without a transaction, and
 * after its last index inside one.
 */
it('creates the triggers and the validity indexes in the order of the blueprint, in a migration transaction or not, on Db2', function (string $capture): void {
    $sql = Db2PretendConnection::{$capture}(function (): void {
        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            MigrateUtils::timestamps($table, hasSoftDelete: true, hasValidity: true);
        });
    });

    $ddl = array_values(array_filter($sql, static fn (string $statement): bool => ! str_starts_with($statement, 'select') && ! str_starts_with($statement, 'SET SCHEMA')));
    $derived = 'REFERENCING NEW AS N FOR EACH ROW SET N.is_deleted = CASE WHEN N.deleted_at IS NULL THEN 0 ELSE 1 END';

    expect($ddl)->toHaveCount(9)
        ->and($ddl[0])->toStartWith('create table widgets (')
        ->and(array_slice($ddl, 1))->toBe([
            'create index widgets_created_at_idx on widgets(created_at)',
            "CREATE OR REPLACE TRIGGER widgets_is_deleted_insert_trigger NO CASCADE BEFORE INSERT ON widgets {$derived}",
            "CREATE OR REPLACE TRIGGER widgets_is_deleted_update_trigger NO CASCADE BEFORE UPDATE ON widgets {$derived}",
            'create index widgets_valid_from_idx on widgets(valid_from)',
            'create index widgets_valid_to_idx on widgets(valid_to)',
            'create index widgets_validity_idx on widgets(valid_from, valid_to)',
            'create index widgets_validity_deleted_idx on widgets(valid_from, valid_to, is_deleted)',
            'create index widgets_is_deleted_idx on widgets(is_deleted)',
        ]);
})->with(['without a transaction' => 'capture', 'in a migration transaction' => 'captureMigration']);

it('adds the is_deleted triggers after the column it adds to an existing Db2 table, without a transaction', function (): void {
    $sql = Db2PretendConnection::capture(function (): void {
        Schema::table('widgets', function (Blueprint $table): void {
            MigrateUtils::timestamps($table, hasCreateUpdate: false, hasSoftDelete: true);
        });
    }, 'db2_expressc_odbc');

    $position = static fn (string $needle): int|string|false => array_key_first(array_filter($sql, static fn (string $statement): bool => str_contains($statement, $needle)));

    expect($position('add column is_deleted'))->toBeInt()
        ->and($position('widgets_is_deleted_insert_trigger'))->toBeGreaterThan($position('add column is_deleted'))
        ->and($position('widgets_is_deleted_update_trigger'))->toBeGreaterThan($position('widgets_is_deleted_insert_trigger'));
});

it('sets is_deleted on the rows an existing Db2 table holds when it adds the column, after its triggers', function (string $driver): void {
    $sql = Db2PretendConnection::capture(function (): void {
        Schema::table('widgets', function (Blueprint $table): void {
            MigrateUtils::timestamps($table, hasCreateUpdate: false, hasSoftDelete: true);
        });
    }, $driver);

    $backfill = 'UPDATE widgets SET is_deleted = CASE WHEN deleted_at IS NULL THEN 0 ELSE 1 END WHERE deleted_at IS NOT NULL';
    $position = static fn (string $needle): int|string|false => array_key_first(array_filter($sql, static fn (string $statement): bool => str_contains($statement, $needle)));

    expect($sql)->toContain($backfill)
        ->and($position('UPDATE widgets SET is_deleted'))->toBeGreaterThan($position('widgets_is_deleted_update_trigger'));
})->with(['db2_ibmi_odbc', 'db2_expressc_odbc']);

it('updates no row of a Db2 table it creates with is_deleted', function (): void {
    $sql = Db2PretendConnection::capture(function (): void {
        Schema::create('widgets', function (Blueprint $table): void {
            $table->id();
            MigrateUtils::timestamps($table, hasSoftDelete: true);
        });
    }, 'db2_expressc_odbc');

    expect(implode("\n", $sql))->not->toContain('UPDATE widgets');
});

it('tolerates dropping a Db2 trigger that does not exist, however the driver reports it', function (?string $sql_state, string $message, bool $tolerated): void {
    $previous = new PDOException($message);
    $previous->errorInfo = [$sql_state, -204, $message];
    $pretend = Db2PretendConnection::make();
    $pretend->useDefaultSchemaGrammar();
    $connection = Mockery::mock(DB2Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('db2_ibmi_odbc');
    $connection->shouldReceive('getQueryGrammar')->andReturn($pretend->getQueryGrammar());
    $connection->shouldReceive('unprepared')->times($tolerated ? 2 : 1)
        ->andThrow(new QueryException('db2', 'DROP TRIGGER widgets_is_deleted_insert_trigger', [], $previous));

    $drop = static fn (): mixed => new ReflectionMethod(MigrateUtils::class, 'dropBooleanTriggers')
        ->invoke(null, new Blueprint($pretend, 'widgets'), 'deleted', $connection);

    if ($tolerated) {
        expect($drop())->toBeNull();

        return;
    }

    expect($drop)->toThrow(QueryException::class);
})->with([
    'undefined object' => ['42704', 'SQLSTATE[42704]: Undefined object', true],
    'ODBC table or view not found' => ['42S02', 'SQLSTATE[42S02]: Base table or view not found', true],
    'SQL0204 in the message only' => ['HY000', '[IBM][System i Access ODBC Driver][DB2 for i5/OS]SQL0204 - WIDGETS_IS_DELETED_INSERT_TRIGGER in LARAPLATE type *N not found.', true],
    'any other error' => ['42501', 'SQLSTATE[42501]: SQL0551 - Not authorized', false],
]);
