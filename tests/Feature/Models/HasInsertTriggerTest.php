<?php

declare(strict_types=1);

use Laraplate\Core\Tests\Stubs\Database\InsertTriggerStubModel;
use Laraplate\Core\Tests\Stubs\Database\SqlServerScriptedConnection;

afterEach(function (): void {
    InsertTriggerStubModel::$scripted = null;
});

it('sets the key SQL Server gives in the batch of the insert, as Eloquent runs an insert', function (int|string $id): void {
    $connection = InsertTriggerStubModel::$scripted = SqlServerScriptedConnection::answering((object) ['id' => $id]);

    $model = InsertTriggerStubModel::query()->create(['name' => 'first']);

    expect($model->getKey())->toBe(42)
        ->and($connection->beforeQueryRuns)->toBe(1)
        ->and($connection->hasModifiedRecords())->toBeTrue()
        ->and($connection->statements)->toHaveCount(1)
        ->and($connection->statements[0])->toStartWith('SET NOCOUNT ON; insert into')
        // NOCOUNT must not outlive the batch when it is not a prepared statement.
        ->and($connection->statements[0])->toEndWith('SELECT CAST(SCOPE_IDENTITY() AS BIGINT) AS id; SET NOCOUNT OFF');
})->with(['an integer' => [42], 'a numeric string' => ['42']]);

it('refuses a NULL identity instead of giving the model key 0', function (?object $row): void {
    InsertTriggerStubModel::$scripted = SqlServerScriptedConnection::answering($row);

    expect(static fn (): InsertTriggerStubModel => InsertTriggerStubModel::query()->create(['name' => 'first']))
        ->toThrow(LogicException::class, 'SQL Server gave no identity for the insert into trigger_stub: SCOPE_IDENTITY() is NULL');
})->with(['a NULL identity' => [(object) ['id' => null]], 'no row' => [null]]);

it('sets no key and runs nothing under pretend', function (): void {
    $connection = InsertTriggerStubModel::$scripted = SqlServerScriptedConnection::answering((object) ['id' => 42]);
    $model = new InsertTriggerStubModel(['name' => 'first']);

    $connection->pretend(static function () use ($model): void {
        $model->save();
    });

    expect($model->getKey())->toBeNull()
        ->and($connection->statements)->toHaveCount(1);
});

it('turns NOCOUNT off on its own when the server aborts the batch, and reports the insert error', function (): void {
    $failure = new RuntimeException('Conversion failed when converting the varchar value to data type int.');
    $connection = InsertTriggerStubModel::$scripted = SqlServerScriptedConnection::failing($failure);

    expect(static fn (): InsertTriggerStubModel => InsertTriggerStubModel::query()->create(['name' => 'first']))
        ->toThrow(RuntimeException::class, 'Conversion failed');

    expect($connection->statements)->toHaveCount(2)
        ->and($connection->statements[0])->toStartWith('SET NOCOUNT ON; insert into')
        ->and($connection->statements[1])->toBe('SET NOCOUNT OFF');
});
