<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Closure;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\PostgresConnection;
use LogicException;
use Override;
use PDO;

/**
 * A PostgreSQL 16 connection that never opens a PDO, for tests that only check the SQL it builds and its order.
 *
 * Laravel's `pretend()` returns from every query callback before the PDO is touched; a query that reaches for it
 * anyway throws. Schema queries return no rows, so the schema builder sees no column and no index.
 */
final class PostgresPretendConnection extends PostgresConnection
{
    public static function make(): self
    {
        $connection = new self(
            static fn (): PDO => throw new LogicException('No PDO in a pretend connection'),
            'laraplate',
            '',
            ['driver' => 'pgsql', 'name' => 'pgsql_pretend', 'prefix' => '', 'search_path' => 'public'],
        );
        $connection->setTransactionManager(new DatabaseTransactionsManager());

        return $connection;
    }

    /**
     * Run the callback with a pretend connection, outside any transaction as a migration without one runs, and
     * return the SQL it produced, in order.
     *
     * @param  Closure(PostgresConnection): void  $callback
     * @return list<string>
     */
    public static function capture(Closure $callback): array
    {
        $connection = self::make();
        $queries = [];

        $connection->beforeExecuting(static function (string $query) use (&$queries): void {
            $queries[] = $query;
        });

        $connection->pretend(static function () use ($callback, $connection): void {
            $callback($connection);
        });

        return $queries;
    }

    /**
     * The version the schema grammar asks for, without a server to ask.
     */
    #[Override]
    public function getServerVersion(): string
    {
        return '16.0';
    }
}
