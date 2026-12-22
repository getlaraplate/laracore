<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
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
        ->and($ada?->two_factor_confirmed_at)->toBe('2026-12-01 10:00:00')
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

it('drops every column it knows on a database migrated before the added columns were recorded', function (): void {
    $users = CoreTables::Users->value;

    // The users table of the test database went through up(): without the record, down() falls back to the columns
    // a run could only add before the record existed.
    Schema::drop(CoreTables::AddedColumns->value);

    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2024_03_30_150000_integrate_users_table.php';
    $migration->down();

    expect(Schema::getColumnListing($users))
        ->toEqualCanonicalizing(['id', 'name', 'email', 'email_verified_at', 'password', 'remember_token', 'created_at', 'updated_at']);
});
