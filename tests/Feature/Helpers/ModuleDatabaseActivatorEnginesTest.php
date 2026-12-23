<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Database\InsertIfMissing;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Models\Module;
use Laraplate\Core\Tests\Stubs\Database\RuntimeConnection;
use Laraplate\Core\Tests\Stubs\Database\SqliteGrammarWithoutInsertOrIgnore;

/*
 * The activator writes the modules table on every database Core configures, through InsertIfMissing: an
 * insert-or-ignore where the grammar compiles one, a check and an insert in a transaction where it does not (Laravel's
 * SQL Server grammar, easi-power's Db2 grammars). On SQLite the grammar is swapped for one without it, so the
 * fallback runs there too; the engines group runs the same tests on each engine's own grammar.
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

/**
 * A second session on the database of the test, which commits on its own. It deletes its Blog row after the test
 * transaction rolls back: MySQL and MariaDB keep a lock on the duplicate key until then.
 */
function activator_race_session(object $test): Connection
{
    $race_config = $test->connection->getConfig();

    // PHP's oci_connect() hands a second connection with the same credentials the session it already has.
    if ($test->connection->getDriverName() === 'oracle') {
        $race_config['options'] = [...($race_config['options'] ?? []), 'cached' => false];
    }

    $race = RuntimeConnection::declare('activator_race', $race_config);
    $table = $test->table;

    (function () use ($race, $table): void {
        $this->beforeApplicationDestroyed(static function () use ($race, $table): void {
            $race->table($table)->where('name', 'Blog')->delete();
            DB::purge('activator_race');
        });
    })->call($test);

    return $race;
}

/**
 * Commits the concurrent Blog row once, with the status given, right after the first query of the activator's
 * connection that `$after` accepts.
 *
 * @param  Closure(QueryExecuted): bool  $after
 */
function activator_race_write_after(object $test, Connection $race, Closure $after, bool $active = true): Closure
{
    $written = false;

    DB::listen(static function (QueryExecuted $query) use (&$written, $race, $test, $after, $active): void {
        if ($written || $query->connectionName !== $test->connection->getName() || ! $after($query)) {
            return;
        }

        $written = true;
        $race->table($test->table)->insert(['name' => 'Blog', 'is_active' => $active, 'url' => 'https://concurrent.test', 'created_at' => now(), 'updated_at' => now()]);
    });

    return static function () use (&$written): bool {
        return $written;
    };
}

it('keeps the row a concurrent session wrote between the read of the table and the insert', function (): void {
    if ($this->connection->getDriverName() === 'sqlite') {
        $this->markTestSkipped('The test transaction holds the SQLite database: ModuleDatabaseActivatorSqliteFileTest runs this race on a file database.');
    }

    $race = activator_race_session($this);
    $table = $this->table;
    $written = activator_race_write_after($this, $race, static fn (QueryExecuted $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query->sql)), 'select')
        && mb_stripos($query->sql, $table) !== false);

    $changed = ModuleDatabaseActivator::storeStatuses(['Blog' => false], []);

    expect($written())->toBeTrue()
        ->and($changed)->toBe([])
        ->and($race->table($this->table)->where('name', 'Blog')->value('url'))->toBe('https://concurrent.test')
        ->and((bool) $race->table($this->table)->where('name', 'Blog')->value('is_active'))->toBeTrue()
        ->and($this->connection->table($this->table)->where('name', 'Core')->exists())->toBeTrue();
});

it('keeps the row a concurrent session wrote between the check and the insert, and the transaction usable', function (): void {
    if ($this->connection->getDriverName() === 'sqlite') {
        $this->markTestSkipped('SQLite compiles an insert-or-ignore, so the check and the insert never run apart there; ModuleDatabaseActivatorSqliteFileTest covers its concurrency.');
    }

    if (new InsertIfMissing($this->connection)->compilesInsertOrIgnore()) {
        $this->markTestSkipped('This engine compiles an insert-or-ignore: the check and the insert are one statement, with no window for a concurrent session.');
    }

    $race = activator_race_session($this);

    // The concurrent session commits the Blog row right after the activator found none.
    $written = activator_race_write_after($this, $race, static fn (QueryExecuted $query): bool => in_array('Blog', $query->bindings, true));

    $changed = ModuleDatabaseActivator::storeStatuses(['Blog' => false], []);

    expect($written())->toBeTrue()
        ->and($changed)->toBe([])
        ->and($race->table($this->table)->where('name', 'Blog')->value('url'))->toBe('https://concurrent.test')
        ->and((bool) $race->table($this->table)->where('name', 'Blog')->value('is_active'))->toBeTrue()
        ->and($this->connection->table($this->table)->where('name', 'Core')->exists())->toBeTrue();
});

it('switches on a module it enables whose row a concurrent session wrote off first', function (): void {
    if ($this->connection->getDriverName() === 'sqlite') {
        $this->markTestSkipped('The test transaction holds the SQLite database: a second session cannot write it.');
    }

    $race = activator_race_session($this);
    $table = $this->table;
    $written = activator_race_write_after($this, $race, static fn (QueryExecuted $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query->sql)), 'select')
        && mb_stripos($query->sql, $table) !== false, active: false);

    $changed = ModuleDatabaseActivator::storeStatuses([], ['Blog']);

    expect($written())->toBeTrue()
        ->and($changed)->toBe(['Blog' => true])
        ->and((bool) $this->connection->table($this->table)->where('name', 'Blog')->value('is_active'))->toBeTrue()
        ->and($this->connection->table($this->table)->where('name', 'Blog')->value('url'))->toBe('https://concurrent.test');
});

it('gives a module the status it was asked to set when a concurrent session wrote its row first', function (): void {
    if ($this->connection->getDriverName() === 'sqlite') {
        $this->markTestSkipped('The test transaction holds the SQLite database: a second session cannot write it.');
    }

    if (in_array($this->connection->getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('The update that finds no row holds a gap lock until the test transaction ends, so a second session cannot insert the row in between; outside a transaction the lock ends with the statement.');
    }

    $race = activator_race_session($this);
    $table = $this->table;
    // The concurrent session commits the Blog row, off, right after the activator's update found none.
    $written = activator_race_write_after($this, $race, static fn (QueryExecuted $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query->sql)), 'update')
        && mb_stripos($query->sql, $table) !== false, active: false);

    $activator = new ModuleDatabaseActivator(app());
    $activator->setActiveByName('Blog', true);

    expect($written())->toBeTrue()
        ->and((bool) $this->connection->table($this->table)->where('name', 'Blog')->value('is_active'))->toBeTrue()
        ->and($activator->hasStatus('Blog', true))->toBeTrue();
});
