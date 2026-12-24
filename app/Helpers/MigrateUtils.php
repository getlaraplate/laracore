<?php

declare(strict_types=1);

namespace Laraplate\Core\Helpers;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use InvalidArgumentException;
use Laraplate\Core\Database\BlueprintStatements;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Locking\Locked;
use Laraplate\Core\Models\Concerns\HasValidity;
use Laraplate\Core\Support\Db2Drivers;
use PDOException;

final class MigrateUtils
{
    /**
     * The expression PostgreSQL and SQLite give the generated soft delete flag `is_deleted`.
     */
    public const string IS_DELETED_EXPRESSION = 'deleted_at IS NOT NULL';

    /**
     * The events a Db2 derived-column trigger is created for, one trigger each.
     *
     * @var list<string>
     */
    private const array DB2_TRIGGER_EVENTS = ['insert', 'update'];

    /**
     * Add a portable B-tree index intended for exact and prefix matching.
     *
     * @param  string|list<string>  $columns
     */
    public static function prefixIndex(
        Blueprint $table,
        string|array $columns,
        ?string $name = null,
        ?ConnectionInterface $connection = null,
    ): void {
        $connection = self::connection($connection);
        $normalized_columns = self::normalizeColumns($columns);
        $index_name = $name ?? self::searchIndexName($table->getTable(), $normalized_columns, 'prefix', $connection);
        self::assertIdentifier($index_name);

        $table->index($normalized_columns, $index_name);
    }

    /**
     * Drop an index added by {@see prefixIndex()}, under the same name.
     *
     * @param  string|list<string>  $columns
     */
    public static function dropPrefixIndex(
        Blueprint $table,
        string|array $columns,
        ?string $name = null,
        ?ConnectionInterface $connection = null,
    ): void {
        $index_name = $name ?? self::prefixIndexName($table->getTable(), $columns, $connection);
        self::assertIdentifier($index_name);

        $table->dropIndex($index_name);
    }

    /**
     * The name {@see prefixIndex()} gives an index on the columns of a table when no name is passed.
     *
     * @param  string|list<string>  $columns
     */
    public static function prefixIndexName(string $table, string|array $columns, ?ConnectionInterface $connection = null): string
    {
        return self::searchIndexName($table, self::normalizeColumns($columns), 'prefix', self::connection($connection));
    }

    public static function fuzzyIndex(
        string $table,
        string $column,
        ?string $name = null,
        string $oracleSync = 'on_commit',
        ?ConnectionInterface $connection = null,
    ): void {
        $connection = self::connection($connection);
        self::assertIdentifier($table);
        self::assertIdentifier($column);
        self::assertOracleSync($oracleSync);
        $index_name = $name ?? self::searchIndexName($table, [$column], 'fuzzy', $connection);
        self::assertIdentifier($index_name);

        match ($connection->getDriverName()) {
            'pgsql' => self::createPostgresFuzzyIndex($table, $column, $index_name, $connection),
            'oracle' => self::createOracleContextIndex($table, $column, $index_name, $oracleSync, $connection),
            default => null,
        };
    }

    /**
     * @param  string|list<string>  $columns
     */
    public static function fullTextIndex(
        string $table,
        string|array $columns,
        string $language = 'simple',
        ?string $name = null,
        string $oracleSync = 'manual',
        ?ConnectionInterface $connection = null,
    ): void {
        $connection = self::connection($connection);
        self::assertIdentifier($table);
        self::assertIdentifier($language);
        self::assertOracleSync($oracleSync);
        $normalized_columns = self::normalizeColumns($columns);
        $index_name = $name ?? self::searchIndexName($table, $normalized_columns, 'fulltext', $connection);
        self::assertIdentifier($index_name);

        match ($connection->getDriverName()) {
            'pgsql' => self::createPostgresFullTextIndex($table, $normalized_columns, $language, $index_name, $connection),
            'mysql', 'mariadb' => self::createMysqlFullTextIndex($table, $normalized_columns, $index_name, $connection),
            'oracle' => count($normalized_columns) === 1
                ? self::createOracleContextIndex($table, $normalized_columns[0], $index_name, $oracleSync, $connection)
                : throw new InvalidArgumentException('Oracle CONTEXT indexes require one normalized search-text column.'),
            default => null,
        };
    }

    public static function dropFuzzyIndex(
        string $table,
        string $column,
        ?string $name = null,
        ?ConnectionInterface $connection = null,
    ): void {
        $connection = self::connection($connection);
        self::dropSpecializedSearchIndex(
            $table,
            $name ?? self::searchIndexName($table, [$column], 'fuzzy', $connection),
            $connection,
        );
    }

    /**
     * @param  string|list<string>  $columns
     */
    public static function dropFullTextIndex(
        string $table,
        string|array $columns,
        ?string $name = null,
        ?ConnectionInterface $connection = null,
    ): void {
        $connection = self::connection($connection);
        $normalized_columns = self::normalizeColumns($columns);
        self::dropSpecializedSearchIndex(
            $table,
            $name ?? self::searchIndexName($table, $normalized_columns, 'fulltext', $connection),
            $connection,
        );
    }

    /**
     * Add a unique index over the rows that are not soft-deleted.
     *
     * `unique([..., 'deleted_at'])` does not do this: `deleted_at` is null on every live row, and a null in a
     * unique key makes the row distinct on MySQL, MariaDB, PostgreSQL and SQLite. PostgreSQL, SQLite and SQL Server get
     * a partial (filtered) index; Oracle a function-based index whose key is all null on a deleted row; MySQL and MariaDB a
     * stored `is_live` column (1, or null when deleted) added to the key; Db2 a `live_key` column (0 on a live row, the
     * row id on a deleted one) kept by a pair of triggers and added to the key, because the two Db2 variants have no
     * partial or null-skipping unique index in common. Call it after `Schema::create()`; the
     * table must have `deleted_at`.
     *
     * The `live_key` triggers are BEFORE triggers on both Db2 variants, because the key must hold the value when the
     * unique index is checked. Db2 for LUW refuses a BEFORE trigger that fires on every update of a table that one
     * ancestor reaches through two `set null` foreign keys (SQL20253N), and the `live_key` update trigger does: on
     * LUW a table with a live unique index must not be reached that way.
     *
     * @param  list<string>  $columns
     */
    public static function liveUniqueIndex(
        string $table,
        array $columns,
        string $name,
        ?ConnectionInterface $connection = null,
    ): void {
        $connection = self::connection($connection);
        self::assertIdentifier($table);
        self::assertIdentifier($name);
        array_walk($columns, static fn (string $column) => self::assertIdentifier($column));

        $grammar = $connection->getQueryGrammar();
        $wrapped_columns = array_map(static fn (string $column): string => $grammar->wrap($column), $columns);

        match (Db2Drivers::family($connection->getDriverName())) {
            // SQL Server ignores storedAs(), so is_live would stay null on every row; it has filtered indexes.
            'pgsql', 'sqlite', 'sqlsrv' => $connection->statement(sprintf(
                'CREATE UNIQUE INDEX %s ON %s (%s) WHERE %s IS NULL',
                $grammar->wrap($name),
                $grammar->wrapTable($table),
                implode(', ', $wrapped_columns),
                $grammar->wrap('deleted_at'),
            )),
            'oracle' => $connection->statement(sprintf(
                'CREATE UNIQUE INDEX %s ON %s (%s)',
                $grammar->wrap($name),
                $grammar->wrapTable($table),
                implode(', ', array_map(
                    static fn (string $column): string => sprintf('CASE WHEN %s IS NULL THEN %s END', $grammar->wrap('deleted_at'), $column),
                    $wrapped_columns,
                )),
            )),
            Db2Drivers::FAMILY => self::createDb2LiveUniqueIndex($table, $columns, $wrapped_columns, $name, $connection),
            default => $connection->getSchemaBuilder()->table($table, static function (Blueprint $blueprint) use ($connection, $table, $columns, $name): void {
                if (! $connection->getSchemaBuilder()->hasColumn($table, 'is_live')) {
                    $blueprint->tinyInteger('is_live')->nullable()->storedAs('IF(deleted_at IS NULL, 1, NULL)')->comment('1 on a live row, null on a deleted one, for unique keys over live rows');
                }

                $blueprint->unique([...$columns, 'is_live'], $name);
            }),
        };
    }

    /**
     * Create, when missing, the table of the hierarchy locks on the connection: one row per closure table, keyed by
     * its name, that {@see \Laraplate\Core\Support\Hierarchy\ClosureTableMaintainer::lock()} locks and bumps before
     * any closure write, so writers of one hierarchy run one at a time. Rows are created on the first write.
     *
     * Every connection that holds a closure table needs it; Core's own migration creates it on the default one.
     */
    public static function hierarchyLocksTable(?ConnectionInterface $connection = null): void
    {
        $schema = self::connection($connection)->getSchemaBuilder();
        $locks_table = CoreTables::HierarchyLocks->value;

        if ($schema->hasTable($locks_table)) {
            return;
        }

        $schema->create($locks_table, static function (Blueprint $table) use ($locks_table): void {
            $table->string('name', 128)->comment('The closure table the lock serializes');
            $table->unsignedBigInteger('version')->default(0)->comment('Bumped by every closure write, to detect a stale snapshot');
            $table->primary('name', "{$locks_table}_PK");
        });
    }

    /**
     * Create the closure table `{modelTable}_closure` of a hierarchical model.
     *
     * One row per ancestor and descendant pair, the node itself included at depth 0. Both keys reference the
     * model table's `id` and cascade on delete, so a deleted node takes its own rows with it; the rows that
     * link its ancestors to its descendants are removed by
     * {@see \Laraplate\Core\Support\Hierarchy\ClosureTableMaintainer::detachChildren()} (a model delete) or
     * {@see \Laraplate\Core\Support\Hierarchy\ClosureTableMaintainer::detachSubtreesOf()} (a bulk delete), or rooted by
     * {@see \Laraplate\Core\Support\Hierarchy\ClosureTableMaintainer::rootParentless()} (an owner's cascade). No timestamps: rows
     * are derived from the model table's parent column and rebuilt from it.
     *
     * Assumes the model table's key is a big-integer `id` (as created by `$table->id()`): both keys are
     * `foreignId()` columns referencing it. Creates the hierarchy locks table on the same connection when missing
     * (see {@see self::hierarchyLocksTable()}).
     */
    public static function closureTable(string $modelTable, ?ConnectionInterface $connection = null): void
    {
        $connection = self::connection($connection);
        self::assertIdentifier($modelTable);
        $closure_table = $modelTable . '_closure';
        $depth_index_name = $closure_table . '_descendant_depth_idx';
        self::assertIdentifier($depth_index_name);
        self::hierarchyLocksTable($connection);

        $connection->getSchemaBuilder()->create($closure_table, static function (Blueprint $table) use ($modelTable, $depth_index_name): void {
            $table->foreignId('ancestor_id')->constrained($modelTable)->cascadeOnDelete();
            $table->foreignId('descendant_id')->constrained($modelTable)->cascadeOnDelete();
            $table->unsignedSmallInteger('depth')->comment('Edges between ancestor and descendant; 0 on the self row');
            $table->primary(['ancestor_id', 'descendant_id']);
            $table->index(['descendant_id', 'depth'], $depth_index_name);
        });
    }

    /**
     * Add common timestamp columns to a table.
     *
     * @param  Blueprint  $table  The table blueprint
     * @param  bool  $hasCreateUpdate  Add created_at and updated_at columns
     * @param  bool  $hasSoftDelete  Add soft delete functionality
     * @param  bool  $hasLocks  Add locking columns
     * @param  bool  $hasValidity  Add validity period columns
     * @param  bool  $isValidityRequired  Make valid_from required
     * @param  string|null  $createdAtIndexName  Override the created_at index name
     * @param  bool  $hasUpdatedAt  Add updated_at with created_at; off for an append-only table
     *
     * @throws InvalidArgumentException When invalid parameter combination
     */
    public static function timestamps(
        Blueprint $table,
        bool $hasCreateUpdate = true,
        bool $hasSoftDelete = false,
        bool $hasLocks = false,
        bool $hasValidity = false,
        bool $isValidityRequired = true,
        ?string $createdAtIndexName = null,
        ?ConnectionInterface $connection = null,
        bool $hasUpdatedAt = true,
    ): void {
        $connection = self::connection($connection);
        $schema = $connection->getSchemaBuilder();
        $table_name = $table->getTable();

        if ($hasCreateUpdate) {
            if (! $schema->hasColumn($table_name, Model::CREATED_AT)) {
                $table->timestamp(Model::CREATED_AT)->nullable(false)->useCurrent();
            }

            if ($hasUpdatedAt && ! $schema->hasColumn($table_name, Model::UPDATED_AT)) {
                $table->timestamp(Model::UPDATED_AT)->nullable(false)->useCurrent()->useCurrentOnUpdate();
            }

            self::createDateIndex($table, Model::CREATED_AT, $createdAtIndexName, $connection);
        }

        if ($hasSoftDelete) {
            self::softDeletes($table, $connection);
        }

        if ($hasLocks) {
            self::locked($table, $connection);
        }

        if ($hasValidity) {
            $valid_from_column = HasValidity::validFromKey();
            $valid_to_column = HasValidity::validToKey();

            if (! $schema->hasColumn($table_name, $valid_from_column)) {
                if ($isValidityRequired) {
                    $table->datetime($valid_from_column)->nullable(false)->useCurrent();
                } else {
                    $table->datetime($valid_from_column)->nullable(true);
                }
            }

            if (! $schema->hasColumn($table_name, $valid_to_column)) {
                $table->datetime($valid_to_column)->nullable(true);
            }

            self::createDateIndex($table, $valid_from_column, null, $connection);

            self::createDateIndex($table, $valid_to_column, null, $connection);

            $index_name = $table_name . '_validity_idx';

            if (! $schema->hasIndex($table_name, [$valid_from_column, $valid_to_column]) && ! $schema->hasIndex($table_name, $index_name)) {
                self::createValidityIndex($table, [$valid_from_column, $valid_to_column], $index_name, $connection);
            }
        }

        $index_name = $table_name . '_validity_deleted_idx';

        if ($hasSoftDelete && $hasValidity && ! $schema->hasIndex($table_name, [$valid_from_column, $valid_to_column, 'is_deleted']) && ! $schema->hasIndex($table_name, $index_name)) {
            self::createValidityIndex($table, [$valid_from_column, $valid_to_column, 'is_deleted'], $index_name, $connection);
        }
    }

    /**
     * The columns {@see timestamps()} adds for the parts asked for, whether or not the table has them.
     *
     * @return list<string>
     */
    public static function timestampColumns(
        bool $hasCreateUpdate = true,
        bool $hasSoftDelete = false,
        bool $hasLocks = false,
        bool $hasValidity = false,
        bool $hasUpdatedAt = true,
    ): array {
        $columns = [];

        if ($hasCreateUpdate) {
            $columns[] = Model::CREATED_AT;

            if ($hasUpdatedAt) {
                $columns[] = Model::UPDATED_AT;
            }
        }

        if ($hasSoftDelete) {
            $columns[] = 'deleted_at';
            $columns[] = 'is_deleted';
        }

        if ($hasLocks) {
            $locked = new Locked();

            foreach ([$locked->lockedAtColumn(), $locked->lockedByColumn(), $locked->lockedUntilColumn()] as $column) {
                if ($column !== '' && $column !== '0') {
                    $columns[] = $column;
                }
            }
        }

        if ($hasValidity) {
            $columns[] = HasValidity::validFromKey();
            $columns[] = HasValidity::validToKey();
        }

        return $columns;
    }

    /**
     * Drop common timestamp columns from a table.
     *
     * With `$only`, a column is dropped only when it is in the list: a table shared with the application keeps the
     * columns it had before Laraplate. The indexes {@see timestamps()} names are dropped when present either way,
     * and so are the Db2 triggers of a dropped `is_deleted`.
     *
     * @param  Blueprint  $table  The table blueprint
     * @param  bool  $hasCreateUpdate  Drop created_at and updated_at columns
     * @param  bool  $hasSoftDelete  Drop soft delete functionality
     * @param  bool  $hasLocks  Drop locking columns
     * @param  bool  $hasValidity  Drop validity period columns
     * @param  list<string>|null  $only  The only columns that may be dropped; null for every one
     */
    public static function dropTimestamps(
        Blueprint $table,
        bool $hasCreateUpdate = true,
        bool $hasSoftDelete = false,
        bool $hasLocks = false,
        bool $hasValidity = false,
        ?ConnectionInterface $connection = null,
        ?array $only = null,
    ): void {
        $connection = self::connection($connection);
        $schema = $connection->getSchemaBuilder();
        $table_name = $table->getTable();
        $valid_from_column = HasValidity::validFromKey();
        $valid_to_column = HasValidity::validToKey();
        $allowed = static fn (string $column): bool => $only === null || in_array($column, $only, true);
        $drops = static fn (string $column): bool => $allowed($column) && $schema->hasColumn($table_name, $column);

        // Indexes first, under the names timestamps() gives them: SQLite refuses to drop an indexed
        // column, and the validity index also holds is_deleted.
        if ($hasValidity) {
            self::dropIndexIfPresent($table, $schema, $table_name . '_validity_deleted_idx');
            self::dropIndexIfPresent($table, $schema, $table_name . '_validity_idx');
            self::dropIndexIfPresent($table, $schema, $table_name . '_' . $valid_from_column . '_idx');
            self::dropIndexIfPresent($table, $schema, $table_name . '_' . $valid_to_column . '_idx');
        }

        if ($hasCreateUpdate) {
            self::dropIndexIfPresent($table, $schema, $table_name . '_created_at_idx');

            if ($drops(Model::CREATED_AT)) {
                $table->dropColumn(Model::CREATED_AT);
            }

            if ($drops(Model::UPDATED_AT)) {
                $table->dropColumn(Model::UPDATED_AT);
            }
        }

        if ($hasSoftDelete) {
            self::dropSoftDeletes($table, $connection, $allowed);
        }

        if ($hasLocks) {
            self::dropLocked($table, $schema, $allowed);
        }

        if ($hasValidity) {
            if ($drops($valid_from_column)) {
                $table->dropColumn($valid_from_column);
            }

            if ($drops($valid_to_column)) {
                $table->dropColumn($valid_to_column);
            }
        }
    }

    private static function dropIndexIfPresent(Blueprint $table, SchemaBuilder $schema, string $indexName): void
    {
        if ($schema->hasIndex($table->getTable(), $indexName)) {
            $table->dropIndex($indexName);
        }
    }

    private static function softDeletes(Blueprint $table, Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumn($table->getTable(), 'deleted_at')) {
            $table->softDeletes();
        }

        if (! $schema->hasColumn($table->getTable(), 'is_deleted')) {
            switch (Db2Drivers::family($connection->getDriverName())) {
                case 'pgsql':
                case 'sqlite':
                    $table->boolean('is_deleted')->storedAs(self::IS_DELETED_EXPRESSION)->index($table->getTable() . '_is_deleted_idx')->comment('Whether the entity is deleted');

                    break;
                case 'oracle':
                    // Oracle has virtual columns only (no STORED), computed on read and indexable; yajra's boolean is char(1).
                    $table->boolean('is_deleted')->virtualAs("CASE WHEN deleted_at IS NOT NULL THEN '1' ELSE '0' END")->index($table->getTable() . '_is_deleted_idx')->comment('Whether the entity is deleted');

                    break;
                case 'sqlsrv':
                    // SQL Server ignores storedAs(): a computed column, persisted so it can be indexed.
                    $table->computed('is_deleted', sprintf('CAST(CASE WHEN %s IS NULL THEN 0 ELSE 1 END AS bit)', $connection->getQueryGrammar()->wrap('deleted_at')))
                        ->persisted()->index($table->getTable() . '_is_deleted_idx')->comment('Whether the entity is deleted');

                    break;
                case Db2Drivers::FAMILY:
                    // Db2 has no expression-based generated columns: a trigger keeps the column. The triggers are a
                    // command of the blueprint, so they run once it has added the column, in a transaction or not.
                    $table->boolean('is_deleted')->default(false)->index($table->getTable() . '_is_deleted_idx')->comment('Whether the entity is deleted');
                    self::createBooleanTriggers($table, 'deleted', $connection);

                    break;
                default:
                    // MySQL supporta generated columns
                    $table->boolean('is_deleted')->storedAs('IF(deleted_at IS NULL, 0, 1)')->index($table->getTable() . '_is_deleted_idx')->comment('Whether the entity is deleted');

                    break;
            }
        }
    }

    /**
     * `is_deleted` goes first, with its index: it is computed from `deleted_at`, and no driver drops a
     * column a generated one still reads (Oracle ORA-54031, MySQL error 3108, PostgreSQL without CASCADE).
     *
     * @param  Closure(string): bool  $allowed  Whether a column may be dropped
     */
    private static function dropSoftDeletes(Blueprint $table, Connection $connection, Closure $allowed): void
    {
        // The Db2 is_deleted column is kept by a trigger: drop it before the columns it writes.
        if ($allowed('is_deleted') && Db2Drivers::is($connection->getDriverName())) {
            self::dropBooleanTriggers($table, 'deleted', $connection);
        }

        $schema = $connection->getSchemaBuilder();
        $table_name = $table->getTable();

        if ($allowed('is_deleted') && $schema->hasColumn($table_name, 'is_deleted')) {
            if ($schema->hasIndex($table_name, $table_name . '_is_deleted_idx')) {
                $table->dropIndex($table_name . '_is_deleted_idx');
            }

            $table->dropColumn('is_deleted');
        }

        if ($allowed('deleted_at') && $schema->hasColumn($table_name, 'deleted_at')) {
            $table->dropSoftDeletes();
        }
    }

    /**
     * Adds the three lock columns.
     *
     * There is deliberately no `is_locked` column: a lock is void once
     * {@see Locked::lockedUntilColumn()} has passed, and no engine accepts a non-deterministic
     * expression such as `NOW()` in a generated column. Lock state is therefore computed, by
     * {@see \Laraplate\Core\Locking\Traits\HasLocks::isLocked()} and its matching query scope.
     */
    private static function locked(Blueprint $table, Connection $connection): void
    {
        $schema = $connection->getSchemaBuilder();
        $locked = new Locked();
        $locked_at_column = $locked->lockedAtColumn();

        if ($locked_at_column !== '' && $locked_at_column !== '0' && ! $schema->hasColumn($table->getTable(), $locked_at_column)) {
            $table->timestamp($locked_at_column)->nullable()->comment('The date and time when the entity was locked');
        }

        $locked_by_column = $locked->lockedByColumn();

        if ($locked_by_column !== '' && $locked_by_column !== '0' && ! $schema->hasColumn($table->getTable(), $locked_by_column)) {
            // Holds a users.id, which is bigint unsigned. No foreign key here: a lockable model may
            // live on a connection that does not carry the users table.
            $table->unsignedBigInteger($locked_by_column)->nullable()->comment('The user who locked the entity');
        }

        $locked_until_column = $locked->lockedUntilColumn();

        if ($locked_until_column !== '' && $locked_until_column !== '0' && ! $schema->hasColumn($table->getTable(), $locked_until_column)) {
            $table->timestamp($locked_until_column)->nullable()->index($table->getTable() . '_locked_until_idx')->comment('The moment the lock expires; null means it never does');
        }
    }

    /**
     * @param  Closure(string): bool  $allowed  Whether a column may be dropped
     */
    private static function dropLocked(Blueprint $table, SchemaBuilder $schema, Closure $allowed): void
    {
        $locked = new Locked();
        $locked_until_column = $locked->lockedUntilColumn();

        if ($locked_until_column !== '' && $locked_until_column !== '0' && $allowed($locked_until_column) && $schema->hasColumn($table->getTable(), $locked_until_column)) {
            self::dropIndexIfPresent($table, $schema, $table->getTable() . '_locked_until_idx');
            $table->dropColumn($locked_until_column);
        }

        $locked_at_column = $locked->lockedAtColumn();

        if ($locked_at_column !== '' && $locked_at_column !== '0' && $allowed($locked_at_column) && $schema->hasColumn($table->getTable(), $locked_at_column)) {
            $table->dropColumn($locked_at_column);
        }

        $locked_by_column = $locked->lockedByColumn();

        if ($locked_by_column !== '' && $locked_by_column !== '0' && $allowed($locked_by_column) && $schema->hasColumn($table->getTable(), $locked_by_column)) {
            $table->dropColumn($locked_by_column);
        }

        if ($allowed('is_locked') && $schema->hasColumn($table->getTable(), 'is_locked')) {
            $table->dropColumn('is_locked');
        }
    }

    /**
     * Db2 has no expression-based generated column: a trigger keeps `is_{suffix}` in step with `{suffix}_at`.
     *
     * Both variants get BEFORE triggers that set the column on the row being written. Db2 for LUW refuses a BEFORE
     * trigger that fires on every update of a table that one ancestor reaches through two `set null` foreign keys
     * (SQL20253N), but accepts one that fires on an update of the source column only, which a `set null` never
     * writes: on LUW the update trigger is `BEFORE UPDATE OF {suffix}_at`, on every table. An AFTER trigger that
     * updates the row would do too, but Db2 refuses it inside a MERGE on the same table (SQL0907N), which is what an
     * upsert compiles to.
     *
     * The triggers are added to the blueprint as one of its commands ({@see BlueprintStatements}), after the column
     * they write, so they run once the blueprint has created the table or added the column. A trigger fires only on
     * the rows written after it, so on a table the blueprint does not create an update follows them: it sets the
     * column on the rows the table holds already, a soft-deleted row of an application's table included, as the
     * generated column of the other engines does.
     */
    private static function createBooleanTriggers(Blueprint $table, string $suffix, Connection $connection): void
    {
        $driver_name = $connection->getDriverName();

        if (! Db2Drivers::is($driver_name)) {
            return;
        }

        $grammar = $connection->getQueryGrammar();
        $source_column = $suffix . '_at';
        $wrapped_source = $grammar->wrap($source_column);
        $expression = sprintf('CASE WHEN N.%s IS NULL THEN 0 ELSE 1 END', $wrapped_source);
        $statements = self::db2TriggerStatements(
            $table->getTable(),
            'is_' . $suffix,
            $expression,
            $connection,
            Db2Drivers::isLuw($driver_name) ? $source_column : null,
        );

        if (! $table->creating()) {
            $statements[] = sprintf(
                'UPDATE %s SET %s = CASE WHEN %s IS NULL THEN 0 ELSE 1 END WHERE %s IS NOT NULL',
                $grammar->wrapTable($table->getTable()),
                $grammar->wrap('is_' . $suffix),
                $wrapped_source,
                $wrapped_source,
            );
        }

        BlueprintStatements::add($table, $statements);
    }

    private static function dropBooleanTriggers(Blueprint $table, string $suffix, Connection $connection): void
    {
        if (! Db2Drivers::is($connection->getDriverName())) {
            return;
        }

        $grammar = $connection->getQueryGrammar();

        foreach (self::DB2_TRIGGER_EVENTS as $event) {
            $wrapped_trigger = $grammar->wrap($table->getTable() . '_is_' . $suffix . '_' . $event . '_trigger');

            try {
                $connection->unprepared('DROP TRIGGER ' . $wrapped_trigger);
            } catch (QueryException $exception) {
                throw_unless(self::isDb2UndefinedObject($exception), $exception);
            }
        }
    }

    /**
     * Whether a Db2 statement failed because the object it names does not exist.
     *
     * Db2 reports it as SQLSTATE 42704 (SQL0204); the IBM i Access ODBC driver may map it to the ODBC state 42S02,
     * or leave only the SQL0204 message id in the text.
     */
    private static function isDb2UndefinedObject(QueryException $exception): bool
    {
        $previous = $exception->getPrevious();
        $sql_state = $previous instanceof PDOException ? ($previous->errorInfo[0] ?? null) : null;

        return in_array($sql_state, ['42704', '42S02'], true) || str_contains($exception->getMessage(), 'SQL0204');
    }

    /**
     * Create the two BEFORE triggers, one per event, that keep a derived column of a Db2 table in step with the row.
     *
     * Db2 for LUW refuses `BEFORE INSERT OR UPDATE`, so each event gets its own trigger with the same body, named
     * `<table>_<column>_insert_trigger` and `<table>_<column>_update_trigger`. With `$updateOfColumn` the update
     * trigger fires only on an update of that column.
     */
    private static function createDb2Triggers(string $table, string $column, string $expression, Connection $connection, ?string $updateOfColumn = null): void
    {
        foreach (self::db2TriggerStatements($table, $column, $expression, $connection, $updateOfColumn) as $statement) {
            $connection->unprepared($statement);
        }
    }

    /**
     * The statements of {@see createDb2Triggers()}, one per event.
     *
     * @return non-empty-list<string>
     */
    private static function db2TriggerStatements(string $table, string $column, string $expression, Connection $connection, ?string $updateOfColumn = null): array
    {
        $grammar = $connection->getQueryGrammar();

        return array_map(static fn (string $event): string => sprintf(
            'CREATE OR REPLACE TRIGGER %s NO CASCADE BEFORE %s ON %s REFERENCING NEW AS N FOR EACH ROW SET N.%s = %s',
            $grammar->wrap($table . '_' . $column . '_' . $event . '_trigger'),
            $event === 'update' && $updateOfColumn !== null ? 'UPDATE OF ' . $grammar->wrap($updateOfColumn) : mb_strtoupper($event),
            $grammar->wrapTable($table),
            $grammar->wrap($column),
            $expression,
        ), self::DB2_TRIGGER_EVENTS);
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $wrappedColumns
     */
    private static function createDb2LiveUniqueIndex(
        string $table,
        array $columns,
        array $wrappedColumns,
        string $name,
        Connection $connection,
    ): void {
        $grammar = $connection->getQueryGrammar();
        $schema = $connection->getSchemaBuilder();

        if (! $schema->hasColumn($table, 'live_key')) {
            $schema->table($table, static function (Blueprint $blueprint): void {
                $blueprint->bigInteger('live_key')->default(0)->comment('0 on a live row, the row id on a deleted one, for unique keys over live rows');
            });
            self::createDb2Triggers(
                $table,
                'live_key',
                sprintf('CASE WHEN N.%s IS NULL THEN 0 ELSE N.%s END', $grammar->wrap('deleted_at'), $grammar->wrap('id')),
                $connection,
            );
        }

        $connection->statement(sprintf(
            'CREATE UNIQUE INDEX %s ON %s (%s)',
            $grammar->wrap($name),
            $grammar->wrapTable($table),
            implode(', ', [...$wrappedColumns, $grammar->wrap('live_key')]),
        ));
    }

    private static function createDateIndex(
        Blueprint $table,
        string $column,
        ?string $indexName,
        Connection $connection,
    ): void {
        if ($indexName !== null) {
            self::assertIdentifier($indexName);
        }

        $index_name = $indexName ?? $table->getTable() . '_' . $column . '_idx';
        $driver_name = $connection->getDriverName();

        $schema = $connection->getSchemaBuilder();

        if ($schema->hasIndex($table->getTable(), $column) || $schema->hasIndex($table->getTable(), $index_name)) {
            return;
        }

        // A command of the blueprint, so it runs after the blueprint adds the column. An afterCommit() callback ran
        // before that whenever no migration transaction deferred it, as inside a test's RefreshDatabase transaction.
        $table->index($column, $index_name, $driver_name === 'pgsql' ? 'brin' : null);
    }

    /**
     * Index the validity columns, as a command of the blueprint that adds them, so it runs after they exist in a
     * migration transaction, without one, and inside a test's transaction alike.
     *
     * PostgreSQL leads with `valid_from DESC`, which the blueprint cannot express but as a raw index; the other engines,
     * Db2 included, get a plain index.
     *
     * @param  non-empty-list<string>  $columns  `valid_from` first.
     */
    private static function createValidityIndex(Blueprint $table, array $columns, string $indexName, Connection $connection): void
    {
        if ($connection->getDriverName() !== 'pgsql') {
            $table->index($columns, $indexName);

            return;
        }

        $wrapped = array_map($connection->getQueryGrammar()->wrap(...), $columns);
        $wrapped[0] .= ' DESC';

        $table->rawIndex(implode(', ', $wrapped), $indexName);
    }

    /**
     * @param  string|list<string>  $columns
     * @return list<string>
     */
    private static function normalizeColumns(string|array $columns): array
    {
        $normalized = is_string($columns) ? [$columns] : array_values($columns);

        throw_if($normalized === [], InvalidArgumentException::class, 'At least one search index column is required.');

        foreach ($normalized as $column) {
            throw_unless(is_string($column), InvalidArgumentException::class, 'Search index columns must be strings.');
            self::assertIdentifier($column);
        }

        return $normalized;
    }

    private static function assertIdentifier(string $identifier): void
    {
        throw_unless(
            preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier) === 1,
            InvalidArgumentException::class,
            sprintf('Invalid database identifier [%s].', $identifier),
        );
    }

    private static function assertOracleSync(string $sync): void
    {
        throw_unless(
            in_array($sync, ['manual', 'on_commit'], true),
            InvalidArgumentException::class,
            'Oracle Text sync must be [manual] or [on_commit].',
        );
    }

    /**
     * @param  list<string>  $columns
     */
    private static function searchIndexName(string $table, array $columns, string $suffix, Connection $connection): string
    {
        self::assertIdentifier($table);
        $base = mb_strtolower(implode('_', [$table, ...$columns, $suffix, 'idx']));
        $limit = match (Db2Drivers::family($connection->getDriverName())) {
            'oracle' => 30,
            'pgsql' => 63,
            Db2Drivers::FAMILY => 128,
            default => 64,
        };

        if ($limit >= mb_strlen($base)) {
            return $base;
        }

        $hash = mb_substr(sha1($base), 0, 8);

        return mb_substr($base, 0, $limit - 9) . '_' . $hash;
    }

    private static function createPostgresFuzzyIndex(
        string $table,
        string $column,
        string $indexName,
        Connection $connection,
    ): void {
        $grammar = $connection->getQueryGrammar();
        $connection->unprepared('CREATE EXTENSION IF NOT EXISTS pg_trgm');
        $connection->statement(sprintf(
            'CREATE INDEX %s ON %s USING GIN (%s gin_trgm_ops)',
            $grammar->wrap($indexName),
            $grammar->wrapTable($table),
            $grammar->wrap($column),
        ));
    }

    /**
     * @param  list<string>  $columns
     */
    private static function createPostgresFullTextIndex(
        string $table,
        array $columns,
        string $language,
        string $indexName,
        Connection $connection,
    ): void {
        $grammar = $connection->getQueryGrammar();
        $document = implode(" || ' ' || ", array_map(
            static fn (string $column): string => sprintf("coalesce(%s, '')", $grammar->wrap($column)),
            $columns,
        ));

        $connection->statement(sprintf(
            "CREATE INDEX %s ON %s USING GIN (to_tsvector('%s', %s))",
            $grammar->wrap($indexName),
            $grammar->wrapTable($table),
            $language,
            $document,
        ));
    }

    /**
     * @param  list<string>  $columns
     */
    private static function createMysqlFullTextIndex(
        string $table,
        array $columns,
        string $indexName,
        Connection $connection,
    ): void {
        $grammar = $connection->getQueryGrammar();
        $connection->statement(sprintf(
            'ALTER TABLE %s ADD FULLTEXT INDEX %s (%s)',
            $grammar->wrapTable($table),
            $grammar->wrap($indexName),
            implode(', ', array_map($grammar->wrap(...), $columns)),
        ));
    }

    private static function createOracleContextIndex(
        string $table,
        string $column,
        string $indexName,
        string $sync,
        Connection $connection,
    ): void {
        $parameters = $sync === 'on_commit' ? " PARAMETERS ('SYNC (ON COMMIT)')" : '';
        $grammar = $connection->getQueryGrammar();

        $connection->statement(sprintf(
            'CREATE INDEX %s ON %s (%s) INDEXTYPE IS CTXSYS.CONTEXT%s',
            $grammar->wrap($indexName),
            $grammar->wrapTable($table),
            $grammar->wrap($column),
            $parameters,
        ));
    }

    private static function dropSpecializedSearchIndex(
        string $table,
        string $indexName,
        Connection $connection,
    ): void {
        self::assertIdentifier($table);
        self::assertIdentifier($indexName);

        $grammar = $connection->getQueryGrammar();
        match ($connection->getDriverName()) {
            'mysql', 'mariadb' => $connection->statement(sprintf('ALTER TABLE %s DROP INDEX %s', $grammar->wrapTable($table), $grammar->wrap($indexName))),
            'pgsql', 'oracle' => $connection->statement(sprintf('DROP INDEX %s', $grammar->wrap($indexName))),
            default => null,
        };
    }

    private static function connection(?ConnectionInterface $connection): Connection
    {
        $connection ??= app('db')->connection();

        throw_unless(
            $connection instanceof Connection,
            InvalidArgumentException::class,
            'Migration helpers require a Laravel database connection.',
        );

        return $connection;
    }
}
