<?php

declare(strict_types=1);

namespace Laraplate\Core\Database;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Laraplate\Core\Enums\CoreTables;

/**
 * The columns a Laraplate migration added to a table it shares with the application, so that its rollback drops
 * those and keeps the ones the application had before, with their data.
 *
 * A migration claims the columns it is about to add before it adds them. A column the table already has is never
 * claimed. The claims are rows of `core_added_columns`, one per table and column, on the connection of the table.
 * A run that stops halfway leaves its claims, so the rerun and the rollback still know those columns as Laraplate's.
 * A column of the application that a migration makes required is recorded the same way, as `required`, so that the
 * rollback gives it its nullability back. The first claim on a table also writes a `migrated` row, column `*`, so
 * that a run that found every column in place and claimed none still reads as recorded.
 *
 * A record table created before the change kinds existed has no `change_kind` column: it holds claims only. It is
 * read that way, and it gets the column, its rows as `added`, on the next write.
 *
 * The claims live in a table and not in a column comment: SQLite keeps no column comments, and a comment is a value
 * the application or a schema tool can rewrite.
 */
final readonly class AddedColumns
{
    /**
     * The change of a column a migration added.
     */
    private const string ADDED = 'added';

    /**
     * The change of a nullable column of the application a migration made required.
     */
    private const string REQUIRED = 'required';

    /**
     * The change kind of the row that records that a migration ran on the table.
     */
    private const string MIGRATED = 'migrated';

    /**
     * The column name of the row that records that a migration ran on the table: no column has that name.
     */
    private const string TABLE_MARKER = '*';

    /**
     * The column that holds the change of each row.
     */
    private const string CHANGE_KIND = 'change_kind';

    /**
     * The comment of the change kind column.
     */
    private const string CHANGE_KIND_COMMENT = 'added: the migration added the column; required: it made a nullable column of the application required; migrated: column * records that a migration ran on the table';

    public function __construct(private Connection $connection) {}

    /**
     * Claims the columns of the list the table does not have yet, and returns every column claimed for the table,
     * by this run and by earlier ones. The record table is created on the first claim, which also records that a
     * migration ran on the table.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    public function claim(string $table, array $columns): array
    {
        $schema = $this->connection->getSchemaBuilder();
        $this->createTable();

        $present = array_map(mb_strtolower(...), $schema->getColumnListing($table));
        $claimed = $this->claimed($table) ?? [];
        $new = array_values(array_filter(
            $columns,
            static fn (string $column): bool => ! in_array(mb_strtolower($column), $present, true) && ! in_array($column, $claimed, true),
        ));

        $rows = array_map(
            static fn (string $column): array => ['table_name' => $table, 'column_name' => $column, self::CHANGE_KIND => self::ADDED],
            $new,
        );

        if (! $this->connection->table(CoreTables::AddedColumns->value)->where('table_name', $table)->where('column_name', self::TABLE_MARKER)->exists()) {
            $rows[] = ['table_name' => $table, 'column_name' => self::TABLE_MARKER, self::CHANGE_KIND => self::MIGRATED];
        }

        if ($rows !== []) {
            $this->connection->table(CoreTables::AddedColumns->value)->insert($rows);
        }

        return [...$claimed, ...$new];
    }

    /**
     * Whether the record holds the table: a migration claimed columns on it, made one required, or ran on it and
     * found every column in place. False when the record table does not exist, or holds no row of the table, as a
     * database loaded from a schema dump has it.
     */
    public function recorded(string $table): bool
    {
        if (! $this->connection->getSchemaBuilder()->hasTable(CoreTables::AddedColumns->value)) {
            return false;
        }

        return $this->connection->table(CoreTables::AddedColumns->value)->where('table_name', $table)->exists();
    }

    /**
     * The columns claimed for the table, or null when the record table does not exist: the migration then ran before
     * claims were kept, when it could only add every column it knows.
     *
     * @return list<string>|null
     */
    public function claimed(string $table): ?array
    {
        if (! $this->connection->getSchemaBuilder()->hasTable(CoreTables::AddedColumns->value)) {
            return null;
        }

        return $this->columns($table, self::ADDED);
    }

    /**
     * Records that the migration is about to make a nullable column of the application required. The record table is
     * created when it is missing.
     */
    public function recordRequired(string $table, string $column): void
    {
        $this->createTable();

        $records = $this->connection->table(CoreTables::AddedColumns->value);

        if ($records->clone()->where('table_name', $table)->where('column_name', $column)->exists()) {
            return;
        }

        $records->insert(['table_name' => $table, 'column_name' => $column, self::CHANGE_KIND => self::REQUIRED]);
    }

    /**
     * The columns of the application the migration made required, which were nullable before.
     *
     * @return list<string>
     */
    public function madeRequired(string $table): array
    {
        if (! $this->connection->getSchemaBuilder()->hasTable(CoreTables::AddedColumns->value)) {
            return [];
        }

        return $this->columns($table, self::REQUIRED);
    }

    /**
     * Forgets the claims of the table, once its rollback dropped the columns, and drops the record table when no
     * claim is left.
     */
    public function forget(string $table): void
    {
        $schema = $this->connection->getSchemaBuilder();

        if (! $schema->hasTable(CoreTables::AddedColumns->value)) {
            return;
        }

        $this->connection->table(CoreTables::AddedColumns->value)->where('table_name', $table)->delete();

        if (! $this->connection->table(CoreTables::AddedColumns->value)->exists()) {
            $schema->drop(CoreTables::AddedColumns->value);
        }
    }

    /**
     * Creates the record table, or adds the change kind to one created before the kinds existed, whose rows are all
     * claims.
     */
    private function createTable(): void
    {
        $schema = $this->connection->getSchemaBuilder();

        if ($schema->hasTable(CoreTables::AddedColumns->value)) {
            if (! $this->hasChangeKind()) {
                $schema->table(CoreTables::AddedColumns->value, static function (Blueprint $blueprint): void {
                    $blueprint->string(self::CHANGE_KIND)->default(self::ADDED)->comment(self::CHANGE_KIND_COMMENT);
                });
            }

            return;
        }

        $schema->create(CoreTables::AddedColumns->value, static function (Blueprint $blueprint): void {
            $blueprint->id();
            $blueprint->string('table_name')->comment('The table a Laraplate migration changed');
            $blueprint->string('column_name')->comment('The column the migration added or made required');
            $blueprint->string(self::CHANGE_KIND)->default(self::ADDED)->comment(self::CHANGE_KIND_COMMENT);
            $blueprint->unique(['table_name', 'column_name'], CoreTables::AddedColumns->value . '_UN');
        });
    }

    private function hasChangeKind(): bool
    {
        return $this->connection->getSchemaBuilder()->hasColumn(CoreTables::AddedColumns->value, self::CHANGE_KIND);
    }

    /**
     * The columns of the table recorded with the change kind. A record table without the kind holds claims only.
     *
     * @return list<string>
     */
    private function columns(string $table, string $kind): array
    {
        $query = $this->connection->table(CoreTables::AddedColumns->value)->where('table_name', $table);

        if ($this->hasChangeKind()) {
            $query->where(self::CHANGE_KIND, $kind);
        } elseif ($kind !== self::ADDED) {
            return [];
        }

        $columns = [];

        foreach ($query->orderBy('id')->pluck('column_name') as $column) {
            if (is_string($column)) {
                $columns[] = $column;
            }
        }

        return $columns;
    }
}
