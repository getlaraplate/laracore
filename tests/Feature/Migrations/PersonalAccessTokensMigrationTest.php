<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Core owns the personal access tokens table: Sanctum's columns plus `allowed_cidrs`. Sanctum itself only publishes
 * its migration, so an application that ran `install:api` has the table without that column. The migration creates
 * the table when it is missing, completes it when the column is missing and leaves a complete table alone. Its
 * down() removes only the column Laraplate added, never a table Sanctum or the application may own.
 */

const CORE_PERSONAL_ACCESS_TOKENS_MIGRATION = 'Modules/Core/database/migrations/2025_03_06_214617_create_personal_access_tokens_table.php';

function core_personal_access_tokens_migration(): Migration
{
    return require base_path(CORE_PERSONAL_ACCESS_TOKENS_MIGRATION);
}

/**
 * Creates the table the way Sanctum's published stub does, without Laraplate's column.
 */
function core_create_sanctum_tokens_table(): void
{
    Schema::dropIfExists('personal_access_tokens');
    Schema::create('personal_access_tokens', static function (Blueprint $table): void {
        $table->id();
        $table->morphs('tokenable');
        $table->text('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable()->index();
        $table->timestamps();
    });
}

it('creates the table when it is missing', function (): void {
    Schema::dropIfExists('personal_access_tokens');

    core_personal_access_tokens_migration()->up();

    expect(Schema::hasColumns('personal_access_tokens', [
        'id', 'tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'allowed_cidrs', 'last_used_at', 'expires_at', 'created_at', 'updated_at',
    ]))->toBeTrue();
});

it('adds allowed_cidrs when the table exists without it, keeping the rows', function (): void {
    core_create_sanctum_tokens_table();
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'user',
        'tokenable_id' => 1,
        'name' => 'existing',
        'token' => str_repeat('a', 64),
    ]);

    core_personal_access_tokens_migration()->up();

    expect(Schema::hasColumn('personal_access_tokens', 'allowed_cidrs'))->toBeTrue()
        ->and(DB::table('personal_access_tokens')->where('name', 'existing')->value('allowed_cidrs'))->toBeNull();
});

it('changes nothing when both the table and the column exist', function (): void {
    Schema::dropIfExists('personal_access_tokens');
    $migration = core_personal_access_tokens_migration();
    $migration->up();
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'user',
        'tokenable_id' => 1,
        'name' => 'kept',
        'token' => str_repeat('b', 64),
        'allowed_cidrs' => json_encode(['10.0.0.0/8']),
    ]);
    $columns = Schema::getColumnListing('personal_access_tokens');

    $migration->up();

    expect(Schema::getColumnListing('personal_access_tokens'))->toBe($columns)
        ->and(DB::table('personal_access_tokens')->count())->toBe(1);
});

it('removes only its column on the way down and keeps the table and the rows', function (): void {
    core_create_sanctum_tokens_table();
    DB::table('personal_access_tokens')->insert([
        'tokenable_type' => 'user',
        'tokenable_id' => 1,
        'name' => 'sanctum',
        'token' => str_repeat('c', 64),
    ]);
    $migration = core_personal_access_tokens_migration();
    $migration->up();

    $migration->down();
    $migration->down();

    expect(Schema::hasTable('personal_access_tokens'))->toBeTrue()
        ->and(Schema::hasColumn('personal_access_tokens', 'allowed_cidrs'))->toBeFalse()
        ->and(DB::table('personal_access_tokens')->count())->toBe(1);
});

it('runs the class name rewrite on an application without the tables it rewrites', function (): void {
    Schema::dropIfExists('personal_access_tokens');
    Schema::dropIfExists('notifications');

    $migration = require base_path('Modules/Core/database/migrations/2026_12_19_100000_rename_stored_core_class_names.php');
    $migration->up();
    $migration->down();

    expect(Schema::hasTable('personal_access_tokens'))->toBeFalse()
        ->and(Schema::hasTable('notifications'))->toBeFalse();
});
