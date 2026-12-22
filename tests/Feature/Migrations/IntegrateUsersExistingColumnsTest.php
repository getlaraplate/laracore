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

const INTEGRATE_USERS_MIGRATION = 'Modules/Core/database/migrations/2024_03_30_150000_integrate_users_table.php';

/**
 * Reverts Core's users migration, which leaves the users table of a stock Laravel 13 application, adds the columns
 * of the callback and two users, and returns the migration.
 */
function integrate_users_application_table(Closure $columns): Migration
{
    /** @var Migration $migration */
    $migration = require base_path(INTEGRATE_USERS_MIGRATION);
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
