<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;

/*
 * A Laravel 13 application built from a starter kit has Fortify's two-factor columns on its users table already.
 * Core's users migration keeps each column it would add that exists with a compatible type, and stops before it
 * changes anything when one exists with another type.
 */

/**
 * Reverts Core's users migration, which leaves the users table of a stock Laravel 13 application, adds the columns
 * of the callback and two users, and returns the migration.
 */
function integrate_users_application_table(Closure $columns): Migration
{
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2024_03_30_150000_integrate_users_table.php';
    $migration->down();

    Schema::table(CoreTables::Users->value, static function (Blueprint $table) use ($columns): void {
        $columns($table);
    });

    DB::table(CoreTables::Users->value)->insert([
        ['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'password' => 'secret'],
        ['name' => 'Grace Hopper', 'email' => 'grace@example.test', 'password' => 'secret'],
    ]);

    return $migration;
}

it('keeps the Fortify two-factor columns a users table already has', function (): void {
    $migration = integrate_users_application_table(static function (Blueprint $table): void {
        $table->text('two_factor_secret')->after('password')->nullable();
        $table->text('two_factor_recovery_codes')->after('two_factor_secret')->nullable();
        $table->timestamp('two_factor_confirmed_at')->after('two_factor_recovery_codes')->nullable();
    });
    DB::table(CoreTables::Users->value)->where('email', 'ada@example.test')->update(['two_factor_secret' => 'encrypted-secret']);

    $migration->up();

    $columns = Schema::getColumnListing(CoreTables::Users->value);

    expect(Schema::getConnection()->getDriverName())->toBe('sqlite')
        ->and(array_count_values($columns)['two_factor_secret'])->toBe(1)
        ->and($columns)->toContain('two_factor_recovery_codes', 'two_factor_confirmed_at', 'username', 'preferences', 'social_token')
        ->and(DB::table(CoreTables::Users->value)->where('email', 'ada@example.test')->value('two_factor_secret'))->toBe('encrypted-secret')
        ->and(DB::table(CoreTables::Users->value)->orderBy('id')->pluck('username')->all())->toBe(['ada-lovelace', 'grace-hopper']);
});

it('stops before changing anything when a column it adds exists with another type', function (): void {
    $migration = integrate_users_application_table(static function (Blueprint $table): void {
        $table->integer('preferences')->nullable();
    });

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'The "users.preferences" column is "integer", and Laraplate adds it as json.')
        ->and(Schema::hasColumn(CoreTables::Users->value, 'username'))->toBeFalse()
        ->and(Schema::hasColumn(CoreTables::Users->value, 'lang'))->toBeFalse();
});

it('keeps through a rollback the Fortify columns a users table already had, with their data', function (): void {
    $users = CoreTables::Users->value;
    $migration = integrate_users_application_table(static function (Blueprint $table): void {
        $table->text('two_factor_secret')->after('password')->nullable();
        $table->text('two_factor_recovery_codes')->after('two_factor_secret')->nullable();
        $table->timestamp('two_factor_confirmed_at')->after('two_factor_recovery_codes')->nullable();
    });
    $before = Schema::getColumnListing($users);
    DB::table($users)->where('email', 'ada@example.test')->update([
        'two_factor_secret' => 'encrypted-secret',
        'two_factor_recovery_codes' => 'encrypted-codes',
        'two_factor_confirmed_at' => '2026-12-01 10:00:00',
    ]);

    $migration->up();
    $migration->down();

    $ada = DB::table($users)->where('email', 'ada@example.test')->first();

    expect(Schema::getColumnListing($users))->toEqualCanonicalizing($before)
        ->and($ada?->two_factor_secret)->toBe('encrypted-secret')
        ->and($ada?->two_factor_recovery_codes)->toBe('encrypted-codes')
        // Oracle prints a raw TIMESTAMP(0) with three zero digits: compare to the second.
        ->and(mb_substr((string) $ada?->two_factor_confirmed_at, 0, 19))->toBe('2026-12-01 10:00:00')
        ->and(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse();

    // The table is back as the application had it, so the install can run again.
    $migration->up();

    expect(Schema::hasColumns($users, ['username', 'lang', 'two_factor_secret']))->toBeTrue();
});

it('rolls back a users table that already had license_id and social_id, keeping both with their keys and data', function (): void {
    $users = CoreTables::Users->value;
    $migration = integrate_users_application_table(static function (Blueprint $table): void {
        $table->unsignedBigInteger('license_id')->nullable();
        $table->string('social_id')->nullable()->index('users_social_id_index');
    });
    DB::table($users)->where('email', 'ada@example.test')->update(['license_id' => 7, 'social_id' => 'github-ada']);

    $migration->up();

    // Keys go only on the columns the migration added: these two keep the ones they had, and get none of Laraplate's.
    expect(Schema::hasIndex($users, "{$users}_social_id_IDX"))->toBeFalse()
        ->and(Schema::getForeignKeys($users))->toBe([]);

    $migration->down();

    $ada = DB::table($users)->where('email', 'ada@example.test')->first();

    expect(Schema::hasColumns($users, ['license_id', 'social_id']))->toBeTrue()
        ->and(Schema::hasColumns($users, ['username', 'lang', 'social_service']))->toBeFalse()
        ->and(Schema::hasIndex($users, 'users_social_id_index'))->toBeTrue()
        ->and((int) $ada?->license_id)->toBe(7)
        ->and($ada?->social_id)->toBe('github-ada');
});

/**
 * Migrates a users table that has its own soft deletes, with a deleted user, and returns the migration.
 */
function integrate_users_with_own_soft_deletes(): Migration
{
    $migration = integrate_users_application_table(static function (Blueprint $table): void {
        $table->softDeletes();
    });
    DB::table(CoreTables::Users->value)->where('email', 'grace@example.test')->update(['deleted_at' => '2026-01-01 00:00:00']);
    $migration->up();

    return $migration;
}

/**
 * What a rollback without claims must leave: the explicit columns and the license key gone, the application's soft
 * deletes kept with their data, and a warning naming every kept column.
 */
function integrate_users_expect_unclaimed_rollback(): void
{
    $users = CoreTables::Users->value;
    $kept = ['deleted_at', 'is_deleted', 'locked_at', 'locked_user_id', 'locked_until', 'valid_from', 'valid_to'];

    expect(Schema::hasColumns($users, $kept))->toBeTrue()
        ->and(Schema::hasColumn($users, 'username'))->toBeFalse()
        ->and(Schema::hasColumn($users, 'license_id'))->toBeFalse()
        ->and(Schema::hasColumn($users, 'two_factor_secret'))->toBeFalse()
        ->and(Schema::getForeignKeys($users))->toBe([])
        ->and(DB::table($users)->orderBy('id')->pluck('deleted_at')->all())->toBe([null, '2026-01-01 00:00:00']);

    Log::shouldHaveReceived('warning')->once()->withArgs(
        static fn (string $message): bool => str_contains($message, implode(', ', $kept)) && str_contains($message, '"users"'),
    );

    // The license foreign key is gone, so the licenses table can be rolled back after this.
    Schema::drop(CoreTables::Licenses->value);

    expect(Schema::hasTable(CoreTables::Licenses->value))->toBeFalse();
}

it('keeps the columns it may not have added on a database migrated before the added columns were recorded', function (): void {
    $migration = integrate_users_with_own_soft_deletes();

    // Without the record, down() drops the explicit columns, which only Laraplate could have added before the record
    // existed, and keeps the soft delete, lock and validity columns, which an application may have had.
    Schema::drop(CoreTables::AddedColumns->value);
    Log::spy();

    $migration->down();

    integrate_users_expect_unclaimed_rollback();
});

it('treats a record table without rows, as a schema dump loads it, as a database without the record', function (): void {
    $migration = integrate_users_with_own_soft_deletes();
    DB::table(CoreTables::AddedColumns->value)->delete();
    Log::spy();

    $migration->down();

    integrate_users_expect_unclaimed_rollback();
});

it('gives a nullable username of the application its nullability back on rollback', function (): void {
    $users = CoreTables::Users->value;
    $migration = integrate_users_application_table(static function (Blueprint $table): void {
        $table->string('username')->nullable();
    });
    DB::table($users)->where('email', 'ada@example.test')->update(['username' => 'ada']);
    $nullable = static fn (): ?bool => collect(Schema::getColumns($users))->firstWhere('name', 'username')['nullable'] ?? null;

    $migration->up();

    expect($nullable())->toBeFalse()
        ->and(DB::table($users)->orderBy('id')->pluck('username')->all())->toBe(['ada', 'grace-hopper']);

    $migration->down();

    expect($nullable())->toBeTrue()
        ->and(Schema::hasIndex($users, "{$users}_username_UN"))->toBeFalse()
        ->and(DB::table($users)->orderBy('id')->pluck('username')->all())->toBe(['ada', 'grace-hopper'])
        ->and(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse();
});

it('rolls back nothing on a users table that had every column, such as one restored from another Laraplate database', function (): void {
    $users = CoreTables::Users->value;

    // The users table of the test database has every column already, and no record of a run says so.
    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2024_03_30_150000_integrate_users_table.php';
    Schema::dropIfExists(CoreTables::AddedColumns->value);
    $before = Schema::getColumnListing($users);

    $migration->up();

    expect(Schema::hasTable(CoreTables::AddedColumns->value))->toBeTrue();

    $migration->down();

    expect(Schema::getColumnListing($users))->toEqualCanonicalizing($before)
        ->and(Schema::hasIndex($users, "{$users}_social_id_IDX"))->toBeTrue()
        ->and(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse();
});

it('rolls back the claims of a record table made before the change kinds existed', function (): void {
    $users = CoreTables::Users->value;
    $migration = integrate_users_application_table(static function (Blueprint $table): void {
        $table->string('lang')->nullable();
    });
    $before = Schema::getColumnListing($users);
    $migration->up();

    // The record table as the earlier branch commits created it: the same claims, without a change kind.
    $claims = DB::table(CoreTables::AddedColumns->value)->where('change_kind', 'added')->orderBy('id')->pluck('column_name')->all();
    Schema::drop(CoreTables::AddedColumns->value);
    Schema::create(CoreTables::AddedColumns->value, static function (Blueprint $table): void {
        $table->id();
        $table->string('table_name');
        $table->string('column_name');
        $table->unique(['table_name', 'column_name'], CoreTables::AddedColumns->value . '_UN');
    });

    foreach ($claims as $column) {
        DB::table(CoreTables::AddedColumns->value)->insert(['table_name' => $users, 'column_name' => $column]);
    }

    $migration->down();

    expect(Schema::getColumnListing($users))->toEqualCanonicalizing($before)
        ->and(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse();
});

it('completes a rerun after a failure past the username backfill, which the Db2 for LUW REORG commits', function (bool $applicationUsername): void {
    $users = CoreTables::Users->value;
    $migration = integrate_users_application_table(static function (Blueprint $table) use ($applicationUsername): void {
        if ($applicationUsername) {
            $table->string('username')->nullable();
        }
    });
    $before = Schema::getColumnListing($users);
    $nullable = static fn (): ?bool => collect(Schema::getColumns($users))->firstWhere('name', 'username')['nullable'] ?? null;

    // The first run fails on the first column it adds after the backfill. On Db2 for LUW the REORG has committed the
    // claims, the record of the nullable username and the backfill by then; here nothing is rolled back at all.
    $armed = true;
    Schema::getConnection()->beforeExecuting(static function (string $query) use (&$armed): void {
        if ($armed && str_contains($query, 'add column "lang"')) {
            $armed = false;

            throw new RuntimeException('failed after the REORG');
        }
    });

    expect(fn () => $migration->up())->toThrow(RuntimeException::class, 'failed after the REORG')
        ->and($nullable())->toBeFalse()
        ->and(Schema::hasColumn($users, 'lang'))->toBeFalse();

    $migration->up();

    expect(Schema::hasColumns($users, ['username', 'lang', 'license_id', 'valid_from']))->toBeTrue()
        ->and(DB::table($users)->orderBy('id')->pluck('username')->all())->toBe(['ada-lovelace', 'grace-hopper']);

    $migration->down();

    expect(Schema::getColumnListing($users))->toEqualCanonicalizing($before)
        ->and($nullable())->toBe($applicationUsername ? true : null)
        ->and(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse();
})->with(['a username the migration adds' => false, 'a nullable username of the application' => true]);
