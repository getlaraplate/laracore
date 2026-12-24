<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Models\Module;

/*
 * Two processes that boot at once on a SQLite file database, as workers do after an install. In WAL mode a
 * connection that read inside a transaction cannot write once another one has committed (SQLITE_BUSY_SNAPSHOT,
 * "database is locked"), and SQLite does not wait for it. The activator writes a missing row as one insert-or-ignore,
 * outside any transaction, so a concurrent writer cannot fail it. The connections are of the test's own, outside the
 * RefreshDatabase transaction, which would hold the database.
 */

beforeEach(function (): void {
    config()->set('modules.cache.enabled', false);
    Cache::forget('modules_db_activator_statuses');

    $this->file = tempnam(sys_get_temp_dir(), 'activator') . '.sqlite';
    touch($this->file);
    $this->default = config('database.default');
    $this->table = new Module()->getTable();

    foreach (['activator_file', 'activator_file_race'] as $name) {
        config()->set("database.connections.{$name}", [
            'driver' => 'sqlite',
            'database' => $this->file,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'journal_mode' => 'wal',
            'busy_timeout' => 1000,
        ]);
    }

    DB::connection('activator_file')->getSchemaBuilder()->create($this->table, static function (Blueprint $table): void {
        $table->id();
        $table->string('name')->unique();
        $table->boolean('is_active')->default(true);
        $table->string('url')->nullable();
        $table->timestamps();
    });

    config()->set('database.default', 'activator_file');
});

afterEach(function (): void {
    config()->set('database.default', $this->default);
    DB::purge('activator_file');
    DB::purge('activator_file_race');

    foreach ([$this->file, "{$this->file}-wal", "{$this->file}-shm", mb_substr($this->file, 0, -mb_strlen('.sqlite'))] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('writes the missing rows while a concurrent process writes the same table', function (): void {
    $race = DB::connection('activator_file_race');
    $table = $this->table;
    $written = false;

    // The other process commits the ERP row right after the activator wrote Blog, before it writes ERP.
    DB::listen(static function (QueryExecuted $query) use (&$written, $race, $table): void {
        if ($written || $query->connectionName !== 'activator_file' || ! in_array('Blog', $query->bindings, true)) {
            return;
        }

        $written = true;
        $race->table($table)->insert(['name' => 'ERP', 'is_active' => true, 'url' => 'https://concurrent.test', 'created_at' => now(), 'updated_at' => now()]);
    });

    $changed = ModuleDatabaseActivator::storeStatuses(['Blog' => false, 'ERP' => false], []);

    expect($written)->toBeTrue()
        ->and($changed)->toBe(['Blog' => false, 'Core' => true])
        ->and($race->table($table)->orderBy('name')->pluck('url', 'name')->all())
        ->toBe(['Blog' => null, 'Core' => null, 'ERP' => 'https://concurrent.test']);
});
