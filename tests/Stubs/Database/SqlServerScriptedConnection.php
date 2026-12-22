<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\SqlServerConnection;
use LogicException;
use Override;
use PDO;

/**
 * A SQL Server connection that never opens a PDO and answers every `selectOne()` with the row a test scripts.
 *
 * It records the statements it was given and how many times a query ran its before-query callbacks.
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

    private function __construct(public ?object $row)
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

        return $this->pretending() ? null : $this->row;
    }
}
