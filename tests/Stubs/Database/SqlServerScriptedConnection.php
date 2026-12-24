<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\SqlServerConnection;
use LogicException;
use Override;
use PDO;
use Throwable;

/**
 * A SQL Server connection that never opens a PDO and answers every `selectOne()` with the row a test scripts, or
 * throws the failure it scripts.
 *
 * It records the statements it was given, `selectOne()` and `statement()` alike, and how many times a query ran its
 * before-query callbacks.
 */
final class SqlServerScriptedConnection extends SqlServerConnection
{
    /**
     * The statements `selectOne()` was given, in order.
     *
     * @var list<string>
     */
    public array $statements = [];

    public int $beforeQueryRuns = 0;

    private function __construct(public ?object $row, private readonly ?Throwable $failure = null)
    {
        parent::__construct(
            static fn (): PDO => throw new LogicException('No PDO in a scripted connection'),
            'laraplate',
            '',
            ['driver' => 'sqlsrv', 'name' => 'sqlsrv_scripted', 'prefix' => ''],
        );
        $this->setTransactionManager(new DatabaseTransactionsManager());
    }

    public static function answering(?object $row): self
    {
        return new self($row);
    }

    /**
     * A connection whose `selectOne()` throws the failure, as a batch the server aborts.
     */
    public static function failing(Throwable $failure): self
    {
        return new self(null, $failure);
    }

    /**
     * Records the statement and runs nothing.
     *
     * @param  string  $query
     * @param  array<int|string, mixed>  $bindings
     */
    #[Override]
    public function statement($query, $bindings = []): bool // @pest-ignore-type: Connection declares the parameters untyped, and an override cannot narrow them
    {
        $this->statements[] = $query;

        return true;
    }

    /**
     * A query builder that counts the runs of its before-query callbacks.
     */
    #[Override]
    public function query(): Builder
    {
        return parent::query()->beforeQuery(function (): void {
            $this->beforeQueryRuns++;
        });
    }

    /**
     * The scripted row, or none while pretending, as Laravel's own pretend returns.
     *
     * @param  string  $query
     * @param  array<int|string, mixed>  $bindings
     * @param  bool  $useReadPdo
     */
    #[Override]
    public function selectOne($query, $bindings = [], $useReadPdo = true): ?object // @pest-ignore-type: Connection declares the parameters untyped, and an override cannot narrow them
    {
        $this->statements[] = $query;

        if ($this->failure instanceof Throwable) {
            throw $this->failure;
        }

        return $this->pretending() ? null : $this->row;
    }
}
