<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Support;

use Illuminate\Database\Connection;

/**
 * The columns of a table that carry an Oracle Text CONTEXT index, read once per table and process.
 *
 * `MigrateUtils::fuzzyIndex()` creates a CONTEXT index on Oracle where PostgreSQL gets a trigram index,
 * and the database engine uses it for typo tolerance only on those columns: CONTAINS() fails on a
 * column without one. The lookup reads the schema of the connected user, so tables of another schema
 * (`prefix_schema`) report none. Migrations flush it, see CommandListenerProvider.
 */
final class OracleTextIndexes
{
    /**
     * @var array<string, list<string>>
     */
    private array $columns = [];

    /**
     * @return list<string> lower-cased column names
     */
    public function columns(Connection $connection, string $table): array
    {
        $key = $connection->getName() . '|' . $table;

        return $this->columns[$key] ??= array_values(array_map(
            static fn (object $row): string => mb_strtolower((string) ($row->column_name ?? '')),
            $connection->select(
                "SELECT c.column_name FROM user_indexes i JOIN user_ind_columns c ON c.index_name = i.index_name WHERE i.table_name = ? AND i.ityp_name = 'CONTEXT'",
                [mb_strtoupper($connection->getTablePrefix() . $table)],
            ),
        ));
    }

    public function flush(): void
    {
        $this->columns = [];
    }
}
