<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Laraplate\Core\Database\SqlServer\ForeignKeyEmulation;
use Laraplate\Core\Database\SqlServer\SqlServerConnection;
use Laraplate\Core\Exceptions\SqlServerTransactionLostException;

/**
 * A connection on a mocked PDO: a statement containing "refused" fails like an emulation trigger (or with `$refused_number`), any other runs.
 *
 * @return array{0: SqlServerConnection, 1: Mockery\MockInterface&PDO}
 */
function sqlserverGuardConnection(int $refused_number = ForeignKeyEmulation::ERROR_NUMBER): array
{
    $pdo = Mockery::mock(PDO::class);
    $pdo->shouldReceive('prepare')->andReturnUsing(static function (string $sql) use ($refused_number): PDOStatement {
        if (str_contains($sql, 'refused')) {
            $exception = new PDOException('refused');
            $exception->errorInfo = ['42000', $refused_number, 'Foreign key child_parent_FK: no parent row in parent'];

            throw $exception;
        }

        return Mockery::mock(PDOStatement::class)->shouldIgnoreMissing(true);
    });

    return [new SqlServerConnection($pdo, 'laraplate', '', ['driver' => 'sqlsrv']), $pdo];
}

it('marks the transaction lost on an emulation error and refuses the next statement and the commit', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection();
    $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);

    $connection->beginTransaction();

    expect(fn (): bool => $connection->statement('insert refused'))->toThrow(QueryException::class);
    expect(fn (): bool => $connection->statement('insert ok'))->toThrow(SqlServerTransactionLostException::class);
    expect(fn () => $connection->commit())->toThrow(SqlServerTransactionLostException::class);
});

it('clears the mark when the caller rolls back to level 0', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection();
    $pdo->shouldReceive('beginTransaction')->twice()->andReturn(true);
    $pdo->shouldReceive('inTransaction')->andReturn(true);
    $pdo->shouldReceive('rollBack')->once()->andReturn(true);

    $connection->beginTransaction();
    expect(fn (): bool => $connection->statement('insert refused'))->toThrow(QueryException::class);

    $connection->rollBack();
    $connection->beginTransaction();

    expect($connection->statement('insert ok'))->toBeTrue();
});

it('clears the mark even when the PDO rollback to level 0 fails', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection();
    $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
    $pdo->shouldReceive('inTransaction')->andReturn(true);
    $pdo->shouldReceive('rollBack')->once()->andThrow(new PDOException('rollback failed'));

    $connection->beginTransaction();
    expect(fn (): bool => $connection->statement('insert refused'))->toThrow(QueryException::class);
    expect(fn () => $connection->rollBack())->toThrow(PDOException::class);

    expect($connection->statement('insert ok'))->toBeTrue();
});

it('skips the savepoint rollback of a nested transaction and keeps the mark', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection();
    $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
    $executed = [];
    $pdo->shouldReceive('exec')->andReturnUsing(static function (string $sql) use (&$executed): int {
        $executed[] = $sql;

        return 0;
    });

    $connection->beginTransaction();

    try {
        $connection->transaction(fn (): bool => $connection->statement('insert refused'));
    } catch (QueryException) {
        // The inner rollback must not touch the lost savepoint.
    }

    expect($executed)->toBe(['SAVE TRANSACTION trans2'])
        ->and($connection->transactionLevel())->toBe(1)
        ->and(fn (): bool => $connection->statement('insert ok'))->toThrow(SqlServerTransactionLostException::class);
});

it('lets an emulation error outside a transaction through without marking anything', function (): void {
    [$connection] = sqlserverGuardConnection();

    expect(fn (): bool => $connection->statement('insert refused'))->toThrow(QueryException::class)
        ->and($connection->statement('insert ok'))->toBeTrue();
});

it('ignores other error numbers', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection(547);
    $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);

    $connection->beginTransaction();

    expect(fn (): bool => $connection->statement('insert refused'))->toThrow(QueryException::class)
        ->and($connection->statement('insert ok'))->toBeTrue();
});

it('refuses to commit a DB::transaction whose closure swallowed an emulation error', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection();
    $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
    $pdo->shouldReceive('inTransaction')->andReturn(true);
    $pdo->shouldReceive('rollBack')->once()->andReturn(true);
    $pdo->shouldNotReceive('commit');

    expect(fn (): string => $connection->transaction(function () use ($connection): string {
        try {
            $connection->statement('insert refused');
        } catch (QueryException) {
            // Swallowed on purpose.
        }

        return 'returned';
    }))->toThrow(SqlServerTransactionLostException::class)
        ->and($connection->transactionLevel())->toBe(0);
});

it('refuses a nested DB::transaction chain whose outer closure swallowed the error', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection();
    $pdo->shouldReceive('beginTransaction')->once()->andReturn(true);
    $pdo->shouldReceive('inTransaction')->andReturn(true);
    $pdo->shouldReceive('rollBack')->once()->andReturn(true);
    $pdo->shouldReceive('exec')->with('SAVE TRANSACTION trans2')->once()->andReturn(0);
    $pdo->shouldNotReceive('commit');

    expect(fn (): string => $connection->transaction(function () use ($connection): string {
        try {
            $connection->transaction(fn (): bool => $connection->statement('insert refused'));
        } catch (QueryException) {
            // Swallowed on purpose.
        }

        return 'outer returned';
    }))->toThrow(SqlServerTransactionLostException::class)
        ->and($connection->transactionLevel())->toBe(0);
});

it('clears a stale mark when a new transaction begins at level 0', function (): void {
    [$connection, $pdo] = sqlserverGuardConnection();
    $pdo->shouldReceive('beginTransaction')->twice()->andReturn(true);
    $pdo->shouldReceive('inTransaction')->andReturn(true);

    $connection->beginTransaction();
    expect(fn (): bool => $connection->statement('insert refused'))->toThrow(QueryException::class);

    // A failed commit leaves level 0 with the mark still set.
    (fn () => $this->transactions = 0)->call($connection);

    $connection->beginTransaction();

    expect($connection->statement('insert ok'))->toBeTrue();
});
