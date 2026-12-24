<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Support;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Search\Contracts\IProfileVectorIndex;
use Override;

/**
 * One partial HNSW index per embedding profile on the pgvector `embedding` column.
 *
 * The column has no dimension, so it can hold vectors of different lengths; an index needs one, so
 * it is an expression index on `embedding::vector(N)` restricted to the rows of one `model_key`.
 * Queries must use the same cast and the same filter to be served by it
 * ({@see \Laraplate\Core\Search\Engines\DatabaseEngine}).
 */
final class PgvectorProfileIndex implements IProfileVectorIndex
{
    private const string NAME_PREFIX = 'me_embedding_';

    private const array OPERATOR_CLASSES = [
        'cosine' => 'vector_cosine_ops',
        'l2' => 'vector_l2_ops',
        'ip' => 'vector_ip_ops',
    ];

    private const array DISTANCE_OPERATORS = [
        'cosine' => '<=>',
        'l2' => '<->',
        'ip' => '<#>',
    ];

    /**
     * @var array<string, true>
     */
    private array $ensured = [];

    /**
     * The index name: a fixed prefix and a hash of the key, so it is a valid identifier (at most
     * 63 bytes) whatever characters the key holds.
     */
    public static function indexName(string $modelKey): string
    {
        return self::NAME_PREFIX . mb_substr(sha1($modelKey), 0, 12);
    }

    /**
     * The distance operator that matches the index operator class of a similarity.
     *
     * @throws InvalidArgumentException
     */
    public static function distanceOperator(string $similarity): string
    {
        return self::DISTANCE_OPERATORS[$similarity] ?? throw self::unknownSimilarity($similarity);
    }

    /**
     * `$concurrently` builds the index with `CREATE INDEX CONCURRENTLY`, which does not block the
     * writers of the table but cannot run inside a transaction.
     *
     * @throws InvalidArgumentException
     *
     * @return list<string>
     */
    public static function statements(string $table, string $modelKey, int $dimensions, string $similarity, bool $concurrently = false): array
    {
        $operator_class = self::OPERATOR_CLASSES[$similarity] ?? throw self::unknownSimilarity($similarity);

        if ($dimensions < 1) {
            throw new InvalidArgumentException("The vector dimensions must be positive, {$dimensions} given.");
        }

        $name = self::quoteIdentifier(self::indexName($modelKey));
        $table = self::quoteIdentifier($table);
        $key = self::quoteLiteral($modelKey);
        $concurrent = $concurrently ? 'CONCURRENTLY ' : '';

        return [
            "CREATE INDEX {$concurrent}IF NOT EXISTS {$name} ON {$table} USING hnsw ((\"embedding\"::vector({$dimensions})) {$operator_class}) WHERE (\"model_key\" = {$key})",
        ];
    }

    /**
     * `$concurrently` drops with `DROP INDEX CONCURRENTLY`, which waits for the transactions using the
     * index instead of taking an ACCESS EXCLUSIVE lock on the table, and cannot run inside a transaction.
     */
    public static function dropStatement(string $modelKey, bool $concurrently = false): string
    {
        return 'DROP INDEX ' . ($concurrently ? 'CONCURRENTLY ' : '') . 'IF EXISTS ' . self::quoteIdentifier(self::indexName($modelKey));
    }

    /**
     * Quotes a string as a SQL literal, the way the index predicate and the search query both write it.
     */
    public static function quoteLiteral(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    /**
     * Only PostgreSQL with the `vector` extension; every other driver, Oracle and Db2 included, has no profile index.
     */
    #[Override]
    public function supports(Connection $connection): bool
    {
        return $connection->getDriverName() === 'pgsql'
            && $connection->table('pg_extension')->where('extname', 'vector')->exists();
    }

    /**
     * The switch path (the `indexes` phase of an embedding model switch): makes sure a valid index
     * exists, repairing one left invalid by a failed concurrent build. A valid index is left alone.
     * Outside a transaction the repair runs under the session advisory lock of the index name, which
     * the writer path ({@see self::ensureOnce()}) also takes around its build, so no build is in
     * progress while the lock is held: an invalid index found under it is a failed build, dropped
     * with `DROP INDEX CONCURRENTLY IF EXISTS` and built again with `CREATE INDEX CONCURRENTLY`;
     * neither blocks the writers of `core_model_embeddings`. Inside a transaction (PostgreSQL refuses
     * both concurrent statements there) it only creates a missing index, plainly.
     */
    #[Override]
    public function ensure(Connection $connection, string $modelKey, int $dimensions, string $similarity): void
    {
        // A catalog read first: CREATE INDEX IF NOT EXISTS takes its ShareLock on the table before
        // it looks at the name, which would queue behind (and block) concurrent writers.
        if ($this->catalogState($connection, $modelKey) === true) {
            $this->ensured[$modelKey] = true;

            return;
        }

        if ($connection->transactionLevel() > 0) {
            $this->create($connection, $modelKey, $dimensions, $similarity, concurrently: false);
            $this->ensured[$modelKey] = true;

            return;
        }

        $name = self::indexName($modelKey);
        $connection->selectOne('SELECT pg_advisory_lock(hashtext(?))', [$name]);

        try {
            if ($this->catalogState($connection, $modelKey) !== true) {
                $connection->statement(self::dropStatement($modelKey, concurrently: true));
                $this->create($connection, $modelKey, $dimensions, $similarity, concurrently: true);
            }
        } finally {
            $connection->selectOne('SELECT pg_advisory_unlock(hashtext(?))', [$name]);
        }

        $this->ensured[$modelKey] = true;
    }

    /**
     * The writer path (the embedding workers, at most once per key in this process): never drops an
     * index. An index the catalog holds under the name, valid or not, counts as present: it may be
     * one another worker is building concurrently, and only the switch path repairs an invalid one.
     * A missing index is created with `CREATE INDEX [CONCURRENTLY] IF NOT EXISTS` (concurrently
     * outside a transaction) under the advisory lock of its name, taken without waiting: when another
     * session holds it, that session is building or repairing the index, and this call leaves it to it.
     * Outside a transaction the lock is the session's and is released in `finally`; inside one it is
     * the transaction's (`pg_try_advisory_xact_lock`), released by the commit or the rollback: after a
     * failed CREATE the transaction is aborted, and an explicit unlock would fail too and hide the
     * error of the CREATE.
     */
    #[Override]
    public function ensureOnce(Connection $connection, string $modelKey, int $dimensions, string $similarity): void
    {
        if (isset($this->ensured[$modelKey])) {
            return;
        }

        if ($this->catalogState($connection, $modelKey) !== null) {
            $this->ensured[$modelKey] = true;

            return;
        }

        $name = self::indexName($modelKey);
        $inTransaction = $connection->transactionLevel() > 0;
        $lock = $connection->selectOne(
            $inTransaction ? 'SELECT pg_try_advisory_xact_lock(hashtext(?)) AS locked' : 'SELECT pg_try_advisory_lock(hashtext(?)) AS locked',
            [$name],
        );

        if (! is_object($lock) || ! (bool) ($lock->locked ?? false)) {
            return;
        }

        if ($inTransaction) {
            $this->create($connection, $modelKey, $dimensions, $similarity, concurrently: false);
            $this->ensured[$modelKey] = true;

            return;
        }

        try {
            $this->create($connection, $modelKey, $dimensions, $similarity, concurrently: true);
        } finally {
            $connection->selectOne('SELECT pg_advisory_unlock(hashtext(?))', [$name]);
        }

        $this->ensured[$modelKey] = true;
    }

    /**
     * Drops the index, with `DROP INDEX CONCURRENTLY` outside a transaction.
     */
    #[Override]
    public function drop(Connection $connection, string $modelKey): void
    {
        $connection->statement(self::dropStatement($modelKey, concurrently: $connection->transactionLevel() === 0));

        unset($this->ensured[$modelKey]);
    }

    private static function unknownSimilarity(string $similarity): InvalidArgumentException
    {
        return new InvalidArgumentException("Unknown vector similarity \"{$similarity}\"; expected cosine, l2 or ip.");
    }

    private static function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private function create(Connection $connection, string $modelKey, int $dimensions, string $similarity, bool $concurrently): void
    {
        $table = $connection->getTablePrefix() . CoreTables::ModelEmbeddings->value;

        foreach (self::statements($table, $modelKey, $dimensions, $similarity, $concurrently) as $statement) {
            $connection->statement($statement);
        }
    }

    /**
     * What the catalog holds under the index name in the current schema: null for no index, true for
     * a valid one, false for one left invalid by a failed concurrent build (or still being built).
     * The name is resolved with `to_regclass()` on the schema-qualified name, so an index of the same
     * name in another schema never matches.
     */
    private function catalogState(Connection $connection, string $modelKey): ?bool
    {
        $row = $connection->selectOne(
            'SELECT x.indisvalid AS valid FROM pg_index x WHERE x.indexrelid = to_regclass(quote_ident(current_schema()) || \'.\' || quote_ident(?))',
            [self::indexName($modelKey)],
        );

        return is_object($row) ? (bool) ($row->valid ?? false) : null;
    }
}
