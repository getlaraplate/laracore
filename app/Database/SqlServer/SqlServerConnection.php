<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\SqlServer;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Grammars\SqlServerGrammar;
use Illuminate\Database\SqlServerConnection as BaseSqlServerConnection;
use Laraplate\Core\Exceptions\SqlServerTransactionLostException;
use Override;

/**
 * The SQL Server connection with the schema grammar Laraplate's migrations need.
 *
 * It also guards the transaction an emulation trigger rolled back: SQL Server aborts the whole transaction when a
 * trigger raises an error, savepoints included, and pdo_sqlsrv silently opens a new one. From the first error carrying
 * {@see ForeignKeyEmulation::ERROR_NUMBER} inside a transaction, every statement and the commit are refused until the
 * caller rolls back to level 0. When the PDO rollback to level 0 itself fails, Laravel keeps level 1 while the mark is
 * cleared (Laravel's own failed-rollback behaviour).
 */
final class SqlServerConnection extends BaseSqlServerConnection
{
    private bool $transactionLost = false;

    #[Override]
    public function beginTransaction(): void
    {
        if ($this->transactionLevel() === 0) {
            $this->transactionLost = false;
        }

        parent::beginTransaction();
    }

    /**
     * Laravel commits through PDO directly, never through {@see self::commit()}, so the refusal is thrown from inside
     * the callback: it then takes the ordinary failure path, which rolls back to the level it started from.
     *
     * @template TReturn
     *
     * @param  Closure(static): TReturn  $callback
     * @param  int  $attempts
     * @return TReturn
     */
    #[Override]
    public function transaction(Closure $callback, $attempts = 1): mixed // @pest-ignore-type: the parent signature is untyped
    {
        return parent::transaction(function (self $connection) use ($callback): mixed {
            $result = $callback($connection);

            $this->refuseLostTransaction();

            return $result;
        }, $attempts);
    }

    #[Override]
    public function commit(): void
    {
        $this->refuseLostTransaction();

        parent::commit();
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     */
    #[Override]
    protected function run($query, $bindings, Closure $callback): mixed // @pest-ignore-type: the parent signature is untyped
    {
        $this->refuseLostTransaction();

        try {
            return parent::run($query, $bindings, $callback);
        } catch (QueryException $query_exception) {
            if ($this->transactionLevel() > 0 && ($query_exception->errorInfo[1] ?? null) === ForeignKeyEmulation::ERROR_NUMBER) {
                $this->transactionLost = true;
            }

            throw $query_exception;
        }
    }

    /**
     * Rolling back to level 0 always reaches PDO and always clears the mark, even when PDO fails: pdo_sqlsrv holds an
     * implicit transaction open. A rollback to a savepoint of a lost transaction does nothing, the savepoint is gone.
     *
     * @param  int  $toLevel
     */
    #[Override]
    protected function performRollBack($toLevel): void // @pest-ignore-type: the parent signature is untyped
    {
        if ($toLevel === 0) {
            try {
                parent::performRollBack($toLevel);
            } finally {
                $this->transactionLost = false;
            }

            return;
        }

        if ($this->transactionLost) {
            return;
        }

        parent::performRollBack($toLevel);
    }

    #[Override]
    protected function getDefaultSchemaGrammar(): SqlServerGrammar
    {
        return new SqlServerSchemaGrammar($this);
    }

    private function refuseLostTransaction(): void
    {
        if ($this->transactionLost && $this->transactionLevel() > 0) {
            throw SqlServerTransactionLostException::afterEmulationTrigger();
        }
    }
}
