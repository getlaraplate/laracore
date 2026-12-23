<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\InsertIfMissing;
use Laraplate\Core\Support\Db2Drivers;
use Laraplate\Core\Tests\Stubs\Database\SqliteGrammarWithoutInsertOrIgnore;

/*
 * InsertIfMissing writes a row only when its unique key is free, through the engine's insert-or-ignore or, on a
 * grammar without one, a check and an insert. The SQLite grammar is swapped for one without it to run the second way.
 */

beforeEach(function (): void {
    Schema::create('insert_if_missing_probes', static function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->string('scope');
        $table->string('label')->nullable();
        $table->unique(['code', 'scope']);
    });

    $this->connection = DB::connection();
});

afterEach(function (): void {
    $this->connection->useDefaultQueryGrammar();
    Schema::dropIfExists('insert_if_missing_probes');
});

dataset('grammars', [
    'the engine grammar' => [false],
    'a grammar without insert-or-ignore' => [true],
]);

it('inserts a row whose key is free and keeps the row that holds a taken key', function (bool $withoutInsertOrIgnore): void {
    $driver = $this->connection->getDriverName();

    if ($withoutInsertOrIgnore) {
        if ($driver !== 'sqlite') {
            $this->markTestSkipped('The grammar swap is a SQLite grammar: on SQL Server and Db2 the engine grammar has no insert-or-ignore already.');
        }

        $this->connection->setQueryGrammar(new SqliteGrammarWithoutInsertOrIgnore($this->connection));
    }

    $insert = new InsertIfMissing($this->connection);

    $first = $insert->insert('insert_if_missing_probes', ['code' => 'a', 'scope' => 'x', 'label' => 'first'], ['code', 'scope']);
    $again = $insert->insert('insert_if_missing_probes', ['code' => 'a', 'scope' => 'x', 'label' => 'second'], ['code', 'scope']);
    $other = $insert->insert('insert_if_missing_probes', ['code' => 'a', 'scope' => 'y', 'label' => 'other'], ['code', 'scope']);

    expect($insert->compilesInsertOrIgnore())->toBe(! $withoutInsertOrIgnore && $driver !== 'sqlsrv' && ! Db2Drivers::is($driver))
        ->and([$first, $again, $other])->toBe([true, false, true])
        ->and($this->connection->table('insert_if_missing_probes')->orderBy('id')->pluck('label')->all())->toBe(['first', 'other']);
})->with('grammars')->group('engines');
