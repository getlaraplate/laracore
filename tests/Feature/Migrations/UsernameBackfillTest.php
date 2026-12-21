<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Support\Db2Drivers;

/*
 * When Laraplate is installed into an existing application, its users table already has rows and no username. The
 * backfill fills it from the name, never from the email, by ascending id, soft-deleted rows included. It only uses
 * portable query builder calls, so the `engines` group runs it on every supported database. The Db2 workflow selects
 * the `db2` group, so the tests on the scratch table carry it too; the round trip of the users migration does not,
 * because it rebuilds the users table of the seeded Db2 database the rest of that group shares.
 */

uses()->group('engines');

const USERNAME_BACKFILL_TABLE = 'username_backfill_users';

beforeEach(function (): void {
    Schema::dropIfExists(USERNAME_BACKFILL_TABLE);
    Schema::create(USERNAME_BACKFILL_TABLE, static function (Blueprint $table): void {
        $table->id();
        $table->string('name')->nullable();
        $table->string('username')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });
});

afterEach(function (): void {
    Schema::dropIfExists(USERNAME_BACKFILL_TABLE);
});

function username_backfill_connection(): Connection
{
    return app('db')->connection();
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
    foreach ($rows as $row) {
        username_backfill_connection()->table(USERNAME_BACKFILL_TABLE)->insert($row + ['username' => null, 'deleted_at' => null]);
    }
}

/**
 * @return array<int, string|null>
 */
function username_backfill_usernames(): array
{
    return username_backfill_connection()->table(USERNAME_BACKFILL_TABLE)->orderBy('id')->pluck('username', 'id')->all();
}

it('slugs the name', function (): void {
    username_backfill_seed([['id' => 1, 'name' => 'José Núñez']]);

    $filled = username_backfill()->run(USERNAME_BACKFILL_TABLE);

    expect($filled)->toBe(1)
        ->and(username_backfill_usernames())->toBe([1 => 'jose-nunez']);
})->group('db2');

it('lets the lowest id keep a shared name', function (): void {
    username_backfill_seed([
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 1, 'name' => 'Anna Rossi'],
    ]);

    username_backfill()->run(USERNAME_BACKFILL_TABLE, chunk: 1);

    expect(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'anna-rossi-2']);
})->group('db2');

it('counts soft-deleted rows as taken', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => 'Luca Bianchi', 'username' => 'luca-bianchi', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 4, 'name' => 'Luca Bianchi'],
    ]);

    username_backfill()->run(USERNAME_BACKFILL_TABLE);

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

    username_backfill()->run(USERNAME_BACKFILL_TABLE);

    expect(username_backfill_usernames())->toBe([1 => 'user-1', 2 => 'user-2', 3 => 'user-3', 4 => 'user-4'])
        ->and(implode(' ', username_backfill_usernames()))->not->toContain('mario');
})->group('db2');

it('suffixes again when the suffixed name is taken', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => 'Someone Else', 'username' => 'anna-rossi-2'],
    ]);

    username_backfill()->run(USERNAME_BACKFILL_TABLE);

    expect(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'anna-rossi-2-2', 3 => 'anna-rossi-2']);
})->group('db2');

it('compares taken names lowercase', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi', 'username' => 'Anna-Rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
    ]);

    username_backfill()->run(USERNAME_BACKFILL_TABLE);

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

it('plans the counts', function (): void {
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => null],
        ['id' => 4, 'name' => 'Luca Bianchi', 'username' => 'luca-bianchi'],
        ['id' => 5, 'name' => 'Luca Bianchi', 'deleted_at' => '2026-01-01 00:00:00'],
    ]);

    $plan = username_backfill()->plan(USERNAME_BACKFILL_TABLE);

    expect($plan)->toBe(['rows' => 4, 'suffixed' => 2])
        ->and(username_backfill_usernames())->toBe([1 => null, 2 => null, 3 => null, 4 => 'luca-bianchi', 5 => null]);
})->group('db2');

it('resumes after the column exists', function (): void {
    // The state a run interrupted after the column was added leaves behind: username nullable, half filled.
    username_backfill_seed([
        ['id' => 1, 'name' => 'Anna Rossi', 'username' => 'anna-rossi'],
        ['id' => 2, 'name' => 'Anna Rossi'],
        ['id' => 3, 'name' => 'Luca Bianchi', 'username' => 'luca-bianchi', 'deleted_at' => '2026-01-01 00:00:00'],
        ['id' => 4, 'name' => 'a@b.it'],
    ]);

    $filled = username_backfill()->complete(USERNAME_BACKFILL_TABLE, chunk: 1);
    $refilled = username_backfill()->complete(USERNAME_BACKFILL_TABLE);
    $column = collect(Schema::getColumns(USERNAME_BACKFILL_TABLE))->firstWhere('name', 'username');
    // Db2 cannot change a column: there the unique index holds the username, and the column stays nullable.
    $can_change = ! Db2Drivers::is(username_backfill_connection()->getDriverName());

    if ($can_change) {
        expect(fn () => username_backfill_connection()->table(USERNAME_BACKFILL_TABLE)->insert(['name' => 'No Username']))->toThrow(QueryException::class);
    }

    expect($filled)->toBe(2)
        ->and($refilled)->toBe(0)
        ->and(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'anna-rossi-2', 3 => 'luca-bianchi', 4 => 'user-4'])
        ->and($column['nullable'] ?? null)->toBe(! $can_change)
        ->and(Schema::hasIndex(USERNAME_BACKFILL_TABLE, USERNAME_BACKFILL_TABLE . '_username_UN', 'unique'))->toBeTrue()
        ->and(Schema::hasColumns(USERNAME_BACKFILL_TABLE, ['id', 'name', 'deleted_at']))->toBeTrue()
        ->and(fn () => username_backfill_connection()->table(USERNAME_BACKFILL_TABLE)->insert(['name' => 'Twin', 'username' => 'anna-rossi']))->toThrow(QueryException::class);
})->group('db2');

it('adds the column to a table without it, filled from the names', function (): void {
    Schema::table(USERNAME_BACKFILL_TABLE, static function (Blueprint $table): void {
        $table->dropColumn('username');
    });
    username_backfill_connection()->table(USERNAME_BACKFILL_TABLE)->insert([['id' => 1, 'name' => 'Anna Rossi'], ['id' => 2, 'name' => null]]);

    username_backfill()->complete(USERNAME_BACKFILL_TABLE);

    expect(username_backfill_usernames())->toBe([1 => 'anna-rossi', 2 => 'user-2']);
})->group('db2');

it('gives an empty table without the column a required, unique username in one step', function (): void {
    Schema::table(USERNAME_BACKFILL_TABLE, static function (Blueprint $table): void {
        $table->dropColumn('username');
    });

    $filled = username_backfill()->complete(USERNAME_BACKFILL_TABLE);
    $column = collect(Schema::getColumns(USERNAME_BACKFILL_TABLE))->firstWhere('name', 'username');

    expect($filled)->toBe(0)
        ->and($column['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex(USERNAME_BACKFILL_TABLE, USERNAME_BACKFILL_TABLE . '_username_UN', 'unique'))->toBeTrue();
})->group('db2');

it('gives the users table a required, unique username through the migration', function (): void {
    $users = CoreTables::Users->value;

    /** @var Migration $migration */
    $migration = require base_path('Modules/Core/database/migrations/2024_03_30_150000_integrate_users_table.php');
    $migration->down();

    expect(Schema::hasColumn($users, 'username'))->toBeFalse();

    $migration->up();

    $column = collect(Schema::getColumns($users))->firstWhere('name', 'username');

    expect($column['nullable'] ?? null)->toBeFalse()
        ->and(Schema::hasIndex($users, "{$users}_username_UN", 'unique'))->toBeTrue()
        ->and(Schema::hasColumns($users, ['lang', 'timezone', 'last_login_at', 'license_id', 'two_factor_secret', 'is_first_login', 'social_id', 'deleted_at', 'is_deleted']))->toBeTrue();
});
