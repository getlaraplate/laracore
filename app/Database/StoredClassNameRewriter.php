<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Laraplate\Core\Support\LegacyModuleNamespace;

/**
 * Rewrites the Laraplate class names stored in a column between the old and the new module root.
 *
 * The namespace map decides every new value, so an application value, a module of a Laraplate name that is not
 * Laraplate's and a value carrying PHP-serialized data stay as they are. While no Laraplate module has left the old
 * root nothing is read at all, which keeps the data migrations free on a fresh database.
 *
 * The filter on the root carries no backslash, so the same query runs on every supported database, Db2 included. A
 * LIKE on a JSON column needs no cast: PostgreSQL's grammar compiles every LIKE on the column cast to text.
 *
 * Duplicates are not merged: on a column under a unique key, a row holding the old spelling of a value next to a row
 * holding the new one makes the update fail. That cannot happen before the rename, and the data migrations run while
 * the application is in maintenance, so nothing writes the new spelling in between.
 */
final readonly class StoredClassNameRewriter
{
    private const int JSON_CHUNK = 200;

    public function __construct(private LegacyModuleNamespace $namespace) {}

    /**
     * Rewrites the old class names of a string column to the new ones.
     *
     * @return int the number of rows changed, 0 when the table or the column does not exist
     */
    public function forward(ConnectionInterface $connection, string $table, string $column): int
    {
        return $this->rewriteValues($connection, $table, $column, LegacyModuleNamespace::OLD_ROOT, $this->namespace->forward(...));
    }

    /**
     * Rewrites the new class names of a string column back to the old ones: the inverse of forward().
     *
     * @return int the number of rows changed, 0 when the table or the column does not exist
     */
    public function backward(ConnectionInterface $connection, string $table, string $column): int
    {
        return $this->rewriteValues($connection, $table, $column, LegacyModuleNamespace::NEW_ROOT, $this->namespace->backward(...));
    }

    /**
     * Rewrites the old class names inside the documents of a JSON column, row by row by primary key.
     *
     * The result counts the rows changed and the documents left whole because a part of them looks serialized; both
     * are 0 when the table or the column does not exist.
     */
    public function forwardJson(ConnectionInterface $connection, string $table, string $column, string $key = 'id'): StoredDocumentsRewrite
    {
        return $this->rewriteDocuments($connection, $table, $column, $key, LegacyModuleNamespace::OLD_ROOT, $this->namespace->forward(...));
    }

    /**
     * Rewrites the new class names inside the documents of a JSON column back to the old ones: the inverse of
     * forwardJson(), with the same counts.
     */
    public function backwardJson(ConnectionInterface $connection, string $table, string $column, string $key = 'id'): StoredDocumentsRewrite
    {
        return $this->rewriteDocuments($connection, $table, $column, $key, LegacyModuleNamespace::NEW_ROOT, $this->namespace->backward(...));
    }

    /**
     * Reads the distinct values holding the root and updates the rows of each value that changes.
     *
     * Updating by value rather than by key also covers a pivot table without an `id`.
     *
     * @param  Closure(string): string  $rewrite
     */
    private function rewriteValues(ConnectionInterface $connection, string $table, string $column, string $root, Closure $rewrite): int
    {
        if (! $this->applies() || ! $this->hasColumn($connection, $table, $column)) {
            return 0;
        }

        $values = $connection->table($table)
            ->where($column, 'like', '%' . $root . '%')
            ->distinct()
            ->pluck($column);
        $changed = 0;

        foreach ($values as $value) {
            if (! is_string($value)) {
                continue;
            }

            $rewritten = $rewrite($value);

            if ($rewritten !== $value) {
                $changed += $connection->table($table)->where($column, $value)->update([$column => $rewritten]);
            }
        }

        return $changed;
    }

    /**
     * Reads the documents holding the root in chunks of primary keys and updates each document that changes.
     *
     * A JSON column cannot be compared for equality on every database, so each row is updated by its key.
     *
     * @param  Closure(string): string  $rewrite
     */
    private function rewriteDocuments(ConnectionInterface $connection, string $table, string $column, string $key, string $root, Closure $rewrite): StoredDocumentsRewrite
    {
        if (! $this->applies() || ! $this->hasColumn($connection, $table, $column)) {
            return new StoredDocumentsRewrite(0, 0);
        }

        $changed = 0;
        $skipped = 0;
        $namespace = $this->namespace;

        $connection->table($table)
            ->select([$key, $column])
            ->where($column, 'like', '%' . $root . '%')
            ->chunkById(self::JSON_CHUNK, static function (Collection $rows) use ($connection, $table, $column, $key, $rewrite, $namespace, &$changed, &$skipped): void {
                foreach ($rows as $row) {
                    $document = $row->{$column} ?? null;

                    if (! is_string($document)) {
                        continue;
                    }

                    if ($namespace->carriesSerializedData($document)) {
                        $skipped++;

                        continue;
                    }

                    $rewritten = $rewrite($document);

                    if ($rewritten !== $document) {
                        $changed += $connection->table($table)->where($key, $row->{$key})->update([$column => $rewritten]);
                    }
                }
            }, $key);

        return new StoredDocumentsRewrite($changed, $skipped);
    }

    /**
     * Whether any Laraplate module has left the old root, the only case with names to rewrite either way.
     */
    private function applies(): bool
    {
        return $this->namespace->appliesToAny();
    }

    private function hasColumn(ConnectionInterface $connection, string $table, string $column): bool
    {
        $schema = $this->concrete($connection)->getSchemaBuilder();

        return $schema->hasTable($table) && $schema->hasColumn($table, $column);
    }

    private function concrete(ConnectionInterface $connection): Connection
    {
        if (! $connection instanceof Connection) {
            throw new InvalidArgumentException('Stored class names can only be rewritten through a database connection with a schema builder.');
        }

        return $connection;
    }
}
