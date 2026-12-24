<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Contracts;

use Illuminate\Database\Connection;

/**
 * Manages the per-embedding-profile vector index of the embeddings table on engines that need one
 * (PostgreSQL with pgvector). Every method is meaningful only where {@see self::supports()} is true.
 */
interface IProfileVectorIndex
{
    /**
     * Whether the connection is PostgreSQL with the pgvector extension installed.
     */
    public function supports(Connection $connection): bool;

    /**
     * Makes sure a valid partial index of a profile exists, repairing an invalid one: the path of the
     * embedding model switch, the only caller that may drop and rebuild an index.
     */
    public function ensure(Connection $connection, string $modelKey, int $dimensions, string $similarity): void;

    /**
     * Creates the partial index of a profile when the catalog holds none under its name, at most once
     * per key in this process: the path of the embedding writers, which never drops an index.
     */
    public function ensureOnce(Connection $connection, string $modelKey, int $dimensions, string $similarity): void;

    /**
     * Drops the partial index of a profile when it exists.
     */
    public function drop(Connection $connection, string $modelKey): void;
}
