<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\AddedColumns;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;
use Laraplate\Core\Support\Db2Drivers;

/*
 * When Laraplate is installed into an existing application, its users table already has rows and no username. The
 * backfill fills it from the name, never from the email, by ascending id, soft-deleted rows included. It only uses
 * portable query builder calls, so the `engines` group runs it on every supported database. The Db2 workflow selects
 * the `db2` group, so the tests on the scratch table carry it too; the round trip of the users migration does not,
 * because it rebuilds the users table of the seeded Db2 database the rest of that group shares.
 */

uses()->group('engines');

/**
 * The scratch table the backfill runs on.
 */
function username_backfill_table(): string
{
    return 'username_backfill_users';
}

beforeEach(function (): void {
    Schema::dropIfExists(username_backfill_table());
    Schema::create(username_backfill_table(), static function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->string('username')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });

    // Registered after RefreshDatabase's rollback, so it runs after it, outside the test transaction: a scratch table
    // that a commit inside the test kept (the REORG of Db2 for LUW) is dropped, the last one too. The rollback
    // disconnected the connection, so it connects again and disconnects as the rollback left it.
    $this->beforeApplicationDestroyed(static function (): void {
        $connection = username_backfill_connection();
        $connection->reconnectIfMissingConnection();
        $connection->getSchemaBuilder()->dropIfExists(username_backfill_table());
        $connection->disconnect();
    });
});

function username_backfill_connection(): Connection
{
    return app('db')->connection();
}

/**
 * Drops the username of the scratch table, so that it stands for an application table that never had one. On Db2 for
 * LUW the schema grammar reorganises the table after the drop, which commits the test transaction: the scratch table
 * outlives the rollback there, and the callback that `beforeEach()` registers drops it.
 */
function username_backfill_drop_username(): void
{
    Schema::table(username_backfill_table(), static function (Blueprint $table): void {
        $table->dropColumn('username');
    });
}

/**
 * Whether a raw users row starts its validity at its creation, to the second. The engines print the two columns
 * differently: on Oracle valid_from is a DATE and created_at a TIMESTAMP(0), which the session prints with three
 * zero fraction digits; SQL Server prints both with milliseconds.
 */
function username_backfill_valid_from_is_creation(object $row): bool
{
    return $row->valid_from !== null && mb_substr((string) $row->valid_from, 0, 19) === mb_substr((string) $row->created_at, 0, 19);
}

/**
 * Reverts Core's users migration, which leaves the users table a stock Laravel 13 application creates, and returns
 * the migration.
 *
 * Oracle commits the test transaction at each DDL statement, like MySQL, but yajra/laravel-oci8 still reports it
 * open, so RefreshDatabase does not see the commit and would leave the next test this users table: the database is
 * marked for a fresh migration instead. Db2 for LUW does the same for the REORG that follows each dropped column and
 * the NOT NULL of the username, which commits the rows the test inserted too.
 */
function username_backfill_stock_users_table(): Migration
{
    $driver = username_backfill_connection()->getDriverName();

    if ($driver === 'oracle' || Db2Drivers::isLuw($driver)) {
        RefreshDatabaseState::$migrated = false;
    }

    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2024_03_30_150000_integrate_users_table.php';
    $migration->down();

    expect(Schema::getColumnListing(CoreTables::Users->value))
        ->toEqualCanonicalizing(['id', 'name', 'email', 'email_verified_at', 'password', 'remember_token', 'created_at', 'updated_at']);

    return $migration;
}

/**
 * Makes the name of the stock users table nullable. Every engine but Db2 changes the column through the schema builder;
 * the Db2 grammar of easi-power/laravel-db2 has no `compileChange()`, so Db2 drops the NOT NULL with SQL, and Db2 for LUW
 * reorganises the table the alter leaves reorg-pending, as {@see UsernameBackfill::makeNullable()} does.
 */
function username_backfill_make_users_name_nullable(): void
{
    $connection = username_backfill_connection();
    $users = CoreTables::Users->value;

    if (! Db2Drivers::is($connection->getDriverName())) {
        Schema::table($users, static function (Blueprint $table): void {
            $table->string('name')->nullable()->change();
        });

        return;
    }

    $grammar = $connection->getQueryGrammar();
    $connection->statement(sprintf('ALTER TABLE %s ALTER COLUMN %s DROP NOT NULL', $grammar->wrapTable($users), $grammar->wrap('name')));

    if (Db2Drivers::isLuw($connection->getDriverName())) {
        $connection->statement(sprintf("CALL SYSPROC.ADMIN_CMD('REORG TABLE %s')", str_replace("'", "''", $grammar->wrapTable($users))));
    }
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<int>
 */
function username_backfill_insert_users(array $rows): array
{
    $ids = [];
    $users = username_backfill_connection()->table(CoreTables::Users->value);

    // Not insertGetId(): yajra/laravel-oci8 compiles it by reading the object of the caller's caller from the
    // backtrace, which a plain function like this one does not have.
    foreach ($rows as $index => $row) {
        $email = "stock-{$index}@example.test";
        $users->clone()->insert($row + ['email' => $email, 'password' => 'secret']);
        $ids[] = (int) $users->clone()->where('email', $email)->value('id');
    }

    return $ids;
}

/**
 * @return array<string, mixed>
 */
function username_backfill_users_column(string $name): array
{
    return collect(Schema::getColumns(CoreTables::Users->value))->firstWhere('name', $name) ?? [];
}

/**
 * The columns the migration adds, with what each holds on a row that existed before it.
 */
function username_backfill_expect_integrated_users(): void
{
    $users = CoreTables::Users->value;

    expect(username_backfill_users_column('username')['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex($users, "{$users}_username_UN", 'unique'))->toBeTrue()
        ->and(Schema::hasColumns($users, [
            'lang', 'timezone', 'last_login_at', 'license_id', 'two_factor_secret', 'two_factor_recovery_codes', 'is_first_login',
            'preferences', 'is_service_account', 'social_id', 'social_service', 'social_token', 'social_refresh_token',
            'social_token_secret', 'deleted_at', 'is_deleted', 'locked_at', 'locked_user_id', 'locked_until', 'valid_from', 'valid_to',
        ]))->toBeTrue()
        ->and(username_backfill_users_column('valid_from')['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex($users, "{$users}_is_deleted_idx"))->toBeTrue()
        ->and(username_backfill_connection()->table($users)->whereNull('valid_from')->count())->toBe(0)
        ->and(username_backfill_connection()->table($users)->where('is_first_login', '!=', 1)->count())->toBe(0)
        ->and(username_backfill_connection()->table($users)->where('is_service_account', '!=', 0)->count())->toBe(0);
}

/**
 * How this database generates the is_deleted column MigrateUtils gives a new table: the shape the users migration
 * must leave on a table with rows too. Each engine reports its own expression (MySQL and SQL Server build another one,
 * Oracle a virtual column, Db2 none), so the users column is compared with a fresh one.
 *
 * @return array{type: string, expression: string|null}|null
 */
function username_backfill_fresh_is_deleted_generation(): ?array
{
    $table = 'username_backfill_fresh';

    Schema::dropIfExists($table);
    Schema::create($table, static function (Blueprint $blueprint): void {
        $blueprint->id();
        MigrateUtils::timestamps($blueprint, hasCreateUpdate: false, hasSoftDelete: true);
    });

    $generation = collect(Schema::getColumns($table))->firstWhere('name', 'is_deleted')['generation'] ?? null;
    Schema::dropIfExists($table);

    return $generation;
}

function username_backfill(): UsernameBackfill
{
    return new UsernameBackfill(username_backfill_connection());
}

/**
 * @param  list<array{id: int, name: ?string, username?: ?string, deleted_at?: ?string}>  $rows
 */
function username_backfill_seed(array $rows): void
{
    username_backfill_insert_rows(array_map(static fn (array $row): array => $row + ['username' => null, 'deleted_at' => null], $rows));
}

/**
 * Insert rows with the ids they give into the scratch table. SQL Server refuses an explicit value for an identity
 * column unless IDENTITY_INSERT is on for the table, so it is on for these inserts alone.
 *
 * @param  list<array<string, mixed>>  $rows
 */
function username_backfill_insert_rows(array $rows): void
{
    $connection = username_backfill_connection();
    $sqlsrv = $connection->getDriverName() === 'sqlsrv';
    $table = $connection->getQueryGrammar()->wrapTable(username_backfill_table());

    if ($sqlsrv) {
        $connection->unprepared("SET IDENTITY_INSERT {$table} ON");
    }

    try {
        foreach ($rows as $row) {
            $connection->table(username_backfill_table())->insert($row);
        }
    } finally {
        if ($sqlsrv) {
            $connection->unprepared("SET IDENTITY_INSERT {$table} OFF");
        }
    }
}

/**
 * Insert one row into the scratch table. On PostgreSQL in a savepoint, so that a refused insert leaves the test
 * transaction usable: it aborts the whole transaction on a failed statement otherwise. The other engines carry on
 * after a refused statement, and on MySQL, MariaDB and Oracle the backfill's DDL has already committed the test
 * transaction, so there is none left to set a savepoint in.
 *
 * @param  array<string, mixed>  $row
 */
function username_backfill_insert_alone(array $row): void
{
    $connection = username_backfill_connection();
    $insert = static fn (): bool => $connection->table(username_backfill_table())->insert($row);

    $connection->getDriverName() === 'pgsql' ? $connection->transaction($insert) : $insert();
}

/**
 * @return array<int, string|null>
 */
function username_backfill_usernames(): array
{
    return username_backfill_connection()->table(username_backfill_table())->orderBy('id')->pluck('username', 'id')->all();
}

it('slugs the name', function (): void {
    username_backfill_seed([['id' => 1, 'name' => 'José Núñez']]);

    $filled = username_backfill()->run(username_backfill_table());

    expect($filled)->toBe(1)
        ->and(username_backfill_usernames())->toBe([1 => 'jose-nunez']);
})->group('db2');

it('lets the lowest id keep a shared name', function (): void {
    username_backfill_seed([
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 1, 'name' => 'Anna Rossi'],
    ]);

    username_backfill()->run(username_backfill_table(), chunk: 1);

    expect(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'anna-rossi-2']);
})->group('db2');

it('counts soft-deleted rows as taken', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => 'Luca Bianchi', 'username' => 'luca-bianchi', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 4, 'name' => 'Luca Bianchi'],
    ]);

    username_backfill()->run(username_backfill_table());

    expect(username_backfill_usernames())->toBe([
        1 => 'anna-rossi',
        2 => 'anna-rossi-2',
        3 => 'luca-bianchi',
        4 => 'luca-bianchi-4',
    ]);
})->group('db2');

it('uses user-id for a null, empty or email-like name', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => null],
        ['id' => 2, 'name' => '!!!'],
        ['id' => 3, 'name' => 'a@b.it'],
        ['id' => 4, 'name' => 'mario.rossi@example.com'],
    ]);

    username_backfill()->run(username_backfill_table());

    expect(username_backfill_usernames())->toBe([1 => 'user-1', 2 => 'user-2', 3 => 'user-3', 4 => 'user-4'])
        ->and(implode(' ', username_backfill_usernames()))->not->toContain('mario');
})->group('db2');

it('suffixes again when the suffixed name is taken', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => 'Someone Else', 'username' => 'anna-rossi-2'],
    ]);

    username_backfill()->run(username_backfill_table());

    expect(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'anna-rossi-2-2', 3 => 'anna-rossi-2']);
})->group('db2');

it('compares taken names lowercase', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi', 'username' => 'Anna-Rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
    ]);

    username_backfill()->run(username_backfill_table());

    expect(username_backfill_usernames())->toBe([1 => 'Anna-Rossi', 2 => 'anna-rossi-2']);
})->group('db2');

it('applies the rule for one row through the taken callback', function (): void {
    $asked = [];
    $taken = ['anna-rossi', 'anna-rossi-7'];
    $is_taken = static function (string $lowercase) use (&$asked, $taken): bool {
        $asked[] = $lowercase;

        return in_array($lowercase, $taken, true);
    };

    $candidate = username_backfill()->candidate('Anna Rossi', 7, $is_taken);

    expect($candidate)->toBe('anna-rossi-7-7')
        ->and($asked)->toBe(['anna-rossi', 'anna-rossi-7', 'anna-rossi-7-7'])
        ->and(username_backfill()->candidate(null, 7, static fn (string $lowercase): bool => false))->toBe('user-7');
})->group('db2');

it('cuts a long name so that the username and its suffixes fit the column', function (): void {
    $name = str_repeat('a', 254) . ' bbb';
    $base = username_backfill()->baseOf($name);
    $taken = [$base, str_repeat('a', 250) . '-1234'];

    $suffixed = username_backfill()->candidate($name, 1234, static fn (string $lowercase): bool => in_array($lowercase, $taken, true));

    // The cut at 255 characters ends on the separator, which is dropped.
    expect($base)->toBe(str_repeat('a', 254))
        ->and($suffixed)->toBe(str_repeat('a', 245) . '-1234-1234')
        ->and(mb_strlen($suffixed))->toBe(255)
        ->and(username_backfill()->baseOf(str_repeat('c', 300)))->toBe(str_repeat('c', 255));
});

it('fills a long name into the column', function (): void {
    username_backfill_seed([
        // 255 characters, as many as the name column holds: the strict engines refuse a longer one.
        ['id' => 1, 'name' => str_repeat('Anna ', 51)],
        ['id' => 2, 'name' => str_repeat('Anna ', 51)],
        // 100 characters whose slug is 300 (`Щ` gives `shh`): the base itself is cut at 255.
        ['id' => 3, 'name' => str_repeat('Щ', 100)],
        ['id' => 4, 'name' => str_repeat('Щ', 100)],
    ]);

    username_backfill()->run(username_backfill_table());

    $usernames = username_backfill_usernames();

    expect(array_map(mb_strlen(...), $usernames))->toBe([1 => 254, 2 => 255, 3 => 255, 4 => 255])
        ->and($usernames[3])->toBe(str_repeat('shh', 85))
        ->and($usernames[4])->toBe(mb_substr(str_repeat('shh', 85), 0, 253) . '-4');
})->group('db2');

it('plans the counts', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => null],
        ['id' => 4, 'name' => 'Luca Bianchi', 'username' => 'luca-bianchi'],
        ['id' => 5, 'name' => 'Luca Bianchi', 'deleted_at' => '2026-01-01 00:00:00'],
    ]);

    $plan = username_backfill()->plan(username_backfill_table());

    expect($plan)->toBe(['rows' => 4, 'suffixed' => 2])
        ->and(username_backfill_usernames())->toBe([1 => null, 2 => null, 3 => null, 4 => 'luca-bianchi', 5 => null]);
})->group('db2');

it('plans the counts on a table without the column, writing nothing', function (): void {
    username_backfill_drop_username();
    username_backfill_insert_rows([
        ['id' => 1, 'name' => 'Anna Rossi', 'deleted_at' => null],
        ['id' => 2, 'name' => 'Anna Rossi', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 3, 'name' => 'a@b.it', 'deleted_at' => null],
        ['id' => 4, 'name' => null, 'deleted_at' => null],
        ['id' => 5, 'name' => 'Luca Bianchi', 'deleted_at' => null],
    ]);
    $columns = Schema::getColumnListing(username_backfill_table());
    $rows = username_backfill_connection()->table(username_backfill_table())->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();

    $plan = username_backfill()->plan(username_backfill_table());

    expect($plan)->toBe(['rows' => 5, 'suffixed' => 1])
        ->and(Schema::getColumnListing(username_backfill_table()))->toBe($columns)
        ->and(username_backfill_connection()->table(username_backfill_table())->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all())->toBe($rows);

    // What the migration then does: the counts are the ones the fill produces.
    $filled = username_backfill()->complete(username_backfill_table());
    $names = username_backfill_connection()->table(username_backfill_table())->orderBy('id')->pluck('name', 'id')->all();
    $suffixed = collect(username_backfill_usernames())
        ->filter(static fn (?string $username, int $id): bool => $username !== (username_backfill()->baseOf(is_string($names[$id] ?? null) ? $names[$id] : null) ?? 'user-' . $id))
        ->count();

    expect(['rows' => $filled, 'suffixed' => $suffixed])->toBe($plan);
})->group('db2');

it('completes the column after an interrupted backfill', function (): void {
    // The state a run interrupted after the column was added leaves behind: username nullable, half filled.
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi', 'username' => 'anna-rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => 'Luca Bianchi', 'username' => 'luca-bianchi', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 4, 'name' => 'a@b.it'],
    ]);

    $filled = username_backfill()->complete(username_backfill_table(), chunk: 1);
    $refilled = username_backfill()->complete(username_backfill_table());
    $column = collect(Schema::getColumns(username_backfill_table()))->firstWhere('name', 'username');

    // Db2 too: its grammar cannot change a column, and the backfill alters it with SQL.
    expect(fn () => username_backfill_insert_alone(['name' => 'No Username']))->toThrow(QueryException::class)
        ->and($filled)->toBe(2)
        ->and($refilled)->toBe(0)
        ->and(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'anna-rossi-2', 3 => 'luca-bianchi', 4 => 'user-4'])
        ->and($column['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex(username_backfill_table(), username_backfill_table() . '_username_UN', 'unique'))->toBeTrue()
        ->and(Schema::hasColumns(username_backfill_table(), ['id', 'name', 'deleted_at']))->toBeTrue()
        ->and(fn () => username_backfill_insert_alone(['name' => 'Twin', 'username' => 'anna-rossi']))->toThrow(QueryException::class);
})->group('db2');

it('makes the column required on Db2 after a backfill of a table with rows', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
    ]);

    $filled = username_backfill()->complete(username_backfill_table());
    $column = collect(Schema::getColumns(username_backfill_table()))
        ->first(static fn (array $column): bool => mb_strtolower((string) $column['name']) === 'username');

    // On Db2 for LUW the alter leaves the table reorg-pending: the unique index and the reads below need the REORG.
    expect($filled)->toBe(2)
        ->and($column['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex(username_backfill_table(), username_backfill_table() . '_username_UN', 'unique'))->toBeTrue()
        ->and(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'anna-rossi-2'])
        ->and(fn () => username_backfill_insert_alone(['id' => 3, 'name' => 'No Username']))->toThrow(QueryException::class);
})->skip(! extension_loaded('pdo_odbc'), 'The Db2 connection needs pdo_odbc; the Db2 workflow loads it.')->group('db2');

it('adds the column to a table without it, filled from the names', function (): void {
    username_backfill_drop_username();
    username_backfill_insert_rows([['id' => 1, 'name' => 'Anna Rossi'], ['id' => 2, 'name' => null]]);

    username_backfill()->complete(username_backfill_table());

    expect(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'user-2']);
})->group('db2');

it('gives an empty table without the column a required, unique username in one step', function (): void {
    username_backfill_drop_username();

    $filled = username_backfill()->complete(username_backfill_table());
    $column = collect(Schema::getColumns(username_backfill_table()))->firstWhere('name', 'username');

    expect($filled)->toBe(0)
        ->and($column['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex(username_backfill_table(), username_backfill_table() . '_username_UN', 'unique'))->toBeTrue();
})->group('db2');

it('gives the users table a required, unique username through the migration', function (): void {
    $users = CoreTables::Users->value;
    $migration = username_backfill_stock_users_table();

    expect(Schema::hasColumn($users, 'username'))->toBeFalse();

    $migration->up();

    $column = collect(Schema::getColumns($users))->firstWhere('name', 'username');

    expect($column['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex($users, "{$users}_username_UN", 'unique'))->toBeTrue()
        ->and(Schema::hasColumns($users, ['lang', 'timezone', 'last_login_at', 'license_id', 'two_factor_secret', 'is_first_login', 'social_id', 'deleted_at', 'is_deleted']))->toBeTrue();
});

it('completes on a stock users table with rows', function (): void {
    $users = CoreTables::Users->value;
    $migration = username_backfill_stock_users_table();

    // An application with soft deletes and a nullable name: the rows of the review's fixture.
    username_backfill_make_users_name_nullable();
    Schema::table($users, static function (Blueprint $table): void {
        $table->softDeletes();
    });

    $ids = username_backfill_insert_users([
        ['name' => 'Anna Rossi', 'created_at' => '2025-01-02 03:04:05'],
        ['name' => 'Anna Rossi', 'deleted_at' => '2026-01-01 00:00:00', 'created_at' => '2025-02-03 04:05:06'],
        ['name' => 'mario.rossi@example.com'],
        ['name' => null],
    ]);

    $migration->up();

    $rows = username_backfill_connection()->table($users)->orderBy('id')->get(['id', 'username', 'is_deleted', 'valid_from', 'created_at']);
    $is_deleted = collect(Schema::getColumns($users))->firstWhere('name', 'is_deleted');

    expect($rows->pluck('username')->all())->toBe(['anna-rossi', 'anna-rossi-' . $ids[1], 'user-' . $ids[2], 'user-' . $ids[3]])
        ->and($rows->pluck('is_deleted')->map(static fn (mixed $flag): int => (int) $flag)->all())->toBe([0, 1, 0, 0])
        ->and($rows->take(2)->map(username_backfill_valid_from_is_creation(...))->all())->toBe([true, true])
        ->and($is_deleted['generation'] ?? null)->toBe(username_backfill_fresh_is_deleted_generation())
        ->and(implode(' ', $rows->pluck('username')->all()))->not->toContain('mario');

    // The comparison above passes when both shapes break alike: where the engine reports MigrateUtils' own expression,
    // it is pinned too.
    $own_expression = match (username_backfill_connection()->getDriverName()) {
        'sqlite' => MigrateUtils::IS_DELETED_EXPRESSION,
        'pgsql' => '(' . MigrateUtils::IS_DELETED_EXPRESSION . ')',
        default => null,
    };

    if ($own_expression !== null) {
        expect($is_deleted['generation'] ?? null)->toBe(['type' => 'stored', 'expression' => $own_expression]);
    }

    username_backfill_expect_integrated_users();

    $migration->down();

    // The application's soft deletes were there before: the rollback keeps deleted_at and what it holds, to the second
    // (SQL Server's datetime reads back with milliseconds).
    expect(Schema::hasColumn($users, 'username'))->toBeFalse()
        ->and(Schema::hasColumn($users, 'is_deleted'))->toBeFalse()
        ->and(Schema::hasColumn($users, 'valid_from'))->toBeFalse()
        ->and(username_backfill_connection()->table($users)->orderBy('id')->pluck('deleted_at')
            ->map(static fn (mixed $deleted_at): ?string => $deleted_at === null ? null : mb_substr((string) $deleted_at, 0, 19))->all())
        ->toBe([null, '2026-01-01 00:00:00', null, null]);
});

it('starts the validity of the existing rows at their creation on a rerun after a run stopped before it did', function (): void {
    // MySQL, MariaDB and Oracle commit each DDL statement: a run that stops after the columns were added and before
    // valid_from was filled leaves the column there, with the time of the migration in it.
    $users = CoreTables::Users->value;
    $migration = username_backfill_stock_users_table();
    username_backfill_insert_users([
        ['name' => 'Anna Rossi', 'created_at' => '2025-01-02 03:04:05'],
        ['name' => 'Mario Bianchi', 'created_at' => '2025-02-03 04:05:06'],
    ]);

    $armed = true;
    username_backfill_connection()->beforeExecuting(static function (string $query) use (&$armed): void {
        if ($armed && str_starts_with(mb_strtolower($query), 'update') && str_contains(mb_strtolower($query), 'valid_from')) {
            $armed = false;

            throw new RuntimeException('stopped before valid_from was filled');
        }
    });

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'stopped before valid_from was filled')
        ->and(Schema::hasColumn($users, 'valid_from'))->toBeTrue();

    $migration->up();

    $rows = username_backfill_connection()->table($users)->orderBy('id')->get(['valid_from', 'created_at']);

    expect($rows->map(username_backfill_valid_from_is_creation(...))->all())
        ->toBe([true, true]);
    username_backfill_expect_integrated_users();
});

it('keeps the values of a valid_from the application had', function (): void {
    $users = CoreTables::Users->value;
    $migration = username_backfill_stock_users_table();
    Schema::table($users, static function (Blueprint $table): void {
        $table->dateTime('valid_from')->nullable();
    });
    username_backfill_insert_users([
        ['name' => 'Anna Rossi', 'created_at' => '2025-01-02 03:04:05', 'valid_from' => '2024-06-07 08:09:10'],
    ]);

    $migration->up();

    expect(mb_substr((string) username_backfill_connection()->table($users)->value('valid_from'), 0, 19))->toBe('2024-06-07 08:09:10');

    $migration->down();

    expect(Schema::hasColumn($users, 'valid_from'))->toBeTrue();
    Schema::table($users, static function (Blueprint $table): void {
        $table->dropColumn('valid_from');
    });
    $migration->up();
});

it('resumes after the column exists', function (): void {
    $users = CoreTables::Users->value;
    $migration = username_backfill_stock_users_table();

    // The state a run interrupted after the column was added leaves behind: username claimed, nullable, half filled.
    // The claim comes before the column, as up() makes it, so the rollback knows the column as Laraplate's.
    new AddedColumns(username_backfill_connection())->claim($users, ['username']);
    Schema::table($users, static function (Blueprint $table): void {
        $table->string('username')->nullable();
    });
    $ids = username_backfill_insert_users([
        ['name' => 'Anna Rossi', 'username' => 'anna-rossi'],
        ['name' => 'Anna Rossi'],
        ['name' => 'Luca Bianchi', 'username' => 'luca-bianchi'],
        ['name' => 'a@b.it'],
    ]);

    $migration->up();

    expect(username_backfill_connection()->table($users)->orderBy('id')->pluck('username')->all())
        ->toBe(['anna-rossi', 'anna-rossi-' . $ids[1], 'luca-bianchi', 'user-' . $ids[3]]);
    username_backfill_expect_integrated_users();

    $migration->down();

    expect(Schema::getColumnListing($users))
        ->toEqualCanonicalizing(['id', 'name', 'email', 'email_verified_at', 'password', 'remember_token', 'created_at', 'updated_at'])
        ->and(username_backfill_connection()->table($users)->count())->toBe(4);
});
