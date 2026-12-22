<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Models\Module;
use Laraplate\Core\Tests\Stubs\Database\SqliteGrammarWithoutInsertOrIgnore;

/*
 * The activator writes the modules table on every database Core configures. Neither Laravel's SQL Server grammar nor
 * easi-power's Db2 grammar compiles an insert-or-ignore, so the activator never uses one. On SQLite the grammar is
 * swapped for one without it; on SQL Server the engines group runs the same tests against the real grammar.
 */

uses()->group('engines');

beforeEach(function (): void {
    config()->set('modules.cache.enabled', false);
    Cache::forget('modules_db_activator_statuses');

    $this->connection = DB::connection(new Module()->getConnectionName());

    if ($this->connection->getDriverName() === 'sqlite') {
        $this->connection->setQueryGrammar(new SqliteGrammarWithoutInsertOrIgnore($this->connection));
    }

    $this->table = new Module()->getTable();
    $this->active = fn (): array => $this->connection->table($this->table)->orderBy('name')->pluck('is_active', 'name')
        ->map(static fn (mixed $active): bool => (bool) $active)->all();
});

afterEach(function (): void {
    $this->connection->useDefaultQueryGrammar();
});

it('creates the missing rows on a grammar without insert-or-ignore, keeping the existing ones', function (): void {
    $this->connection->table($this->table)->whereNot('name', 'Core')->delete();
    $this->connection->table($this->table)->insert(['name' => 'CMS', 'is_active' => false, 'url' => 'https://cms.test', 'created_at' => now(), 'updated_at' => now()]);

    ModuleDatabaseActivator::syncModules();

    expect($this->connection->table($this->table)->pluck('name')->all())->toEqualCanonicalizing(ModuleDatabaseActivator::getAllModulesNames())
        ->and(($this->active)()['CMS'])->toBeFalse()
        ->and($this->connection->table($this->table)->where('name', 'CMS')->value('url'))->toBe('https://cms.test');
});

it('stores the statuses of an install run on a grammar without insert-or-ignore', function (): void {
    $this->connection->table($this->table)->delete();
    $this->connection->table($this->table)->insert([
        ['name' => 'Core', 'is_active' => true, 'url' => null, 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'CMS', 'is_active' => false, 'url' => null, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $changed = ModuleDatabaseActivator::storeStatuses(['Blog' => false, 'ERP' => false, 'CMS' => true], ['MES']);

    expect($changed)->toBe(['Blog' => false, 'ERP' => false, 'MES' => true])
        ->and(($this->active)())->toBe(['Blog' => false, 'CMS' => false, 'Core' => true, 'ERP' => false, 'MES' => true]);
});

it('creates the row of a module it enables when there is none, on a grammar without insert-or-ignore', function (): void {
    $activator = new ModuleDatabaseActivator(app());

    $activator->setActiveByName('Blog', true);

    expect(($this->active)()['Blog'])->toBeTrue()
        ->and($activator->hasStatus('Blog', true))->toBeTrue();
});

it('keeps the row a concurrent session wrote between the check and the insert, and the transaction usable', function (): void {
    if ($this->connection->getDriverName() === 'sqlite' && $this->connection->getDatabaseName() === ':memory:') {
        $this->markTestSkipped('An in-memory SQLite database belongs to one connection: no second session can write to it.');
    }

    $race_config = $this->connection->getConfig();

    // PHP's oci_connect() hands a second connection with the same credentials the session it already has.
    if ($this->connection->getDriverName() === 'oracle') {
        $race_config['options'] = [...($race_config['options'] ?? []), 'cached' => false];
    }

    config()->set('database.connections.activator_race', $race_config);
    $race = DB::connection('activator_race');
    $written = false;

    // The concurrent session commits the Blog row right after the activator found none.
    DB::listen(function (QueryExecuted $query) use (&$written, $race): void {
        if ($written || $query->connectionName !== $this->connection->getName() || ! in_array('Blog', $query->bindings, true)) {
            return;
        }

        $written = true;
        $race->table($this->table)->insert(['name' => 'Blog', 'is_active' => true, 'url' => 'https://concurrent.test', 'created_at' => now(), 'updated_at' => now()]);
    });

    $table = $this->table;

    // After the test transaction rolls back: MySQL and MariaDB keep a lock on the duplicate key until then.
    $this->beforeApplicationDestroyed(static function () use ($race, $table): void {
        $race->table($table)->where('name', 'Blog')->delete();
        DB::purge('activator_race');
    });

    $changed = ModuleDatabaseActivator::storeStatuses(['Blog' => false], []);

    expect($written)->toBeTrue()
        ->and($changed)->toBe([])
        ->and($race->table($this->table)->where('name', 'Blog')->value('url'))->toBe('https://concurrent.test')
        ->and((bool) $race->table($this->table)->where('name', 'Blog')->value('is_active'))->toBeTrue()
        ->and($this->connection->table($this->table)->where('name', 'Core')->exists())->toBeTrue();
});
