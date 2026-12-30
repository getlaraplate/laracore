<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * db:copy writing to the database the suite runs on, from a SQLite file: explicit keys into identity columns, a chunk
 * with more values than one statement binds, and keys that keep growing after the copy. The engines group runs it on
 * every database Core configures.
 */

uses()->group('engines');

const DB_COPY_ENGINES_ROWS = 250;

beforeEach(function (): void {
    $this->source_file = tempnam(sys_get_temp_dir(), 'db-copy-src-');
    $this->target_file = tempnam(sys_get_temp_dir(), 'db-copy-dst-');
    config(['database.connections.copy_source' => [
        'driver' => 'sqlite',
        'database' => $this->source_file,
        'prefix' => '',
        'foreign_key_constraints' => true,
    ]]);

    // A second session on the server of the suite: db:copy purges its target, which must not be the test's own.
    $server = config('database.connections.' . config('database.default'));

    if ($server['driver'] === 'sqlite') {
        $server['database'] = $this->target_file;
    }

    config(['database.connections.copy_server' => $server]);

    foreach (['copy_source', 'copy_server'] as $connection) {
        $schema = Schema::connection($connection);
        $schema->dropIfExists('db_copy_engines_children');
        $schema->dropIfExists('db_copy_engines_parents');
        $schema->create('db_copy_engines_parents', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->boolean('active');
            $table->string('a')->nullable();
            $table->string('b')->nullable();
            $table->string('c')->nullable();
            $table->string('d')->nullable();
            $table->string('e')->nullable();
            $table->string('f')->nullable();
            $table->string('g')->nullable();
            $table->uuid('uuid')->nullable();
        });
        $schema->create('db_copy_engines_children', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parent_id')->constrained('db_copy_engines_parents');
        });
    }

    $rows = array_map(static fn (int $i): array => [
        'id' => $i, 'name' => 'row ' . $i, 'active' => $i % 2, 'a' => 'à', 'b' => null, 'c' => 'c', 'd' => 'd', 'e' => 'e', 'f' => 'f', 'g' => 'g',
    ], range(1, DB_COPY_ENGINES_ROWS));

    foreach (array_chunk($rows, 50) as $chunk) {
        DB::connection('copy_source')->table('db_copy_engines_parents')->insert($chunk);
    }

    DB::connection('copy_source')->table('db_copy_engines_children')->insert(['id' => 7, 'parent_id' => DB_COPY_ENGINES_ROWS]);
});

afterEach(function (): void {
    Schema::connection('copy_server')->dropIfExists('db_copy_engines_children');
    Schema::connection('copy_server')->dropIfExists('db_copy_engines_parents');
    DB::purge('copy_server');
    DB::purge('copy_source');
    @unlink($this->source_file);
    @unlink($this->target_file);
});

it('copies explicit keys into the database of the suite and keeps numbering after them', function (): void {
    $this->artisan('db:copy', [
        'target' => 'copy_server',
        '--source' => 'copy_source',
        '--no-migrate' => true,
        '--only' => ['db_copy_engines_parents', 'db_copy_engines_children'],
        '--chunk' => 1000,
    ])
        ->expectsOutputToContain('2 table(s) copied')
        ->assertSuccessful();

    $parents = DB::connection('copy_server')->table('db_copy_engines_parents');

    expect($parents->clone()->count())->toBe(DB_COPY_ENGINES_ROWS)
        ->and($parents->clone()->where('id', 3)->value('a'))->toBe('à')
        ->and((int) DB::connection('copy_server')->table('db_copy_engines_children')->where('id', 7)->value('parent_id'))->toBe(DB_COPY_ENGINES_ROWS)
        ->and((int) $parents->clone()->insertGetId(['name' => 'next', 'active' => 1]))->toBeGreaterThan(DB_COPY_ENGINES_ROWS);
});

it('reads UUIDs back from the database of the suite in the lower case they were written in', function (): void {
    $uuid = '2d26062e-8ee3-4be5-b723-d336f65f1435';
    DB::connection('copy_server')->table('db_copy_engines_parents')->insert(['name' => 'uuid', 'active' => 1, 'uuid' => $uuid]);

    $this->artisan('db:copy', [
        'target' => 'copy_source',
        '--source' => 'copy_server',
        '--no-migrate' => true,
        '--only' => ['db_copy_engines_parents', 'db_copy_engines_children'],
    ])->assertSuccessful();

    expect(DB::connection('copy_source')->table('db_copy_engines_parents')->value('uuid'))->toBe($uuid);
});
