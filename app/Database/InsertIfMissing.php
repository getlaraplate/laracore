<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use LogicException;
use RuntimeException;

/**
 * Inserts a row unless a unique key already holds it, on every database Core configures. An existing row is never
 * written.
 *
 * Where the query grammar compiles an insert-or-ignore (SQLite, MySQL, MariaDB, PostgreSQL, Oracle) the insert is that
 * one statement: the engine checks the key and waits out a lock on its own, and on SQLite no transaction holds a read
 * snapshot that a concurrent writer can make stale. yajra/laravel-oci8 compiles it as a MERGE matched on every column
 * of the row, so on Oracle a row that differs in any column but the key raises the duplicate key error, which counts
 * as "already there" too.
 *
 * Laravel's SQL Server grammar and easi-power's Db2 grammars compile none. There the check and the insert run in one
 * transaction, a savepoint when one is already open, so that the unique violation of a row a concurrent session
 * wrote in between rolls back only this insert. A deadlock or a lock timeout runs it again, up to three times, when
 * no outer transaction is open.
 */
final readonly class InsertIfMissing
{
    private const int ATTEMPTS = 3;

    public function __construct(private Connection $connection) {}

    /**
     * Inserts the row and tells whether it did.
     *
     * @param  array<string, mixed>  $row
     * @param  non-empty-list<string>  $uniqueBy  The columns of the unique key, all of them in `$row`.
     */
    public function insert(string $table, array $row, array $uniqueBy): bool
    {
        try {
            if ($this->compilesInsertOrIgnore()) {
                return $this->connection->table($table)->insertOrIgnore($row) > 0;
            }

            return $this->connection->transaction(function () use ($table, $row, $uniqueBy): bool {
                if ($this->connection->table($table)->where(array_intersect_key($row, array_flip($uniqueBy)))->exists()) {
                    return false;
                }

                return $this->connection->table($table)->insert($row);
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /**
     * Whether the connection's query grammar compiles an insert-or-ignore. Laravel's base grammar throws a
     * RuntimeException for it, easi-power's Db2 gateway grammar a LogicException.
     */
    public function compilesInsertOrIgnore(): bool
    {
        try {
            $this->connection->getQueryGrammar()->compileInsertOrIgnore($this->connection->query()->from('probe'), [['probe' => 1]]);

            return true;
        } catch (RuntimeException|LogicException) {
            return false;
        }
    }
}
