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
 *
 * The claims live in a table and not in a column comment: SQLite keeps no column comments, and a comment is a value
 * the application or a schema tool can rewrite.
 */
final readonly class AddedColumns
{
    public function __construct(private Connection $connection) {}

    /**
     * Claims the columns of the list the table does not have yet, and returns every column claimed for the table,
     * by this run and by earlier ones. The record table is created on the first claim.
     *
     * @param  list<string>  $columns
     * @return list<string>
     */
    public function claim(string $table, array $columns): array
    {
        $schema = $this->connection->getSchemaBuilder();

        if (! $schema->hasTable(CoreTables::AddedColumns->value)) {
            $schema->create(CoreTables::AddedColumns->value, static function (Blueprint $blueprint): void {
                $blueprint->id();
                $blueprint->string('table_name')->comment('The table a Laraplate migration added the column to');
                $blueprint->string('column_name')->comment('The column the migration added');
                $blueprint->unique(['table_name', 'column_name'], CoreTables::AddedColumns->value . '_UN');
            });
        }

        $present = array_map(mb_strtolower(...), $schema->getColumnListing($table));
        $claimed = $this->claimed($table) ?? [];
        $new = array_values(array_filter(
            $columns,
            static fn (string $column): bool => ! in_array(mb_strtolower($column), $present, true) && ! in_array($column, $claimed, true),
        ));

        if ($new !== []) {
            $this->connection->table(CoreTables::AddedColumns->value)->insert(array_map(
                static fn (string $column): array => ['table_name' => $table, 'column_name' => $column],
                $new,
            ));
        }

        return [...$claimed, ...$new];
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

        /** @var list<string> $columns */
        $columns = $this->connection->table(CoreTables::AddedColumns->value)
            ->where('table_name', $table)
            ->orderBy('id')
            ->pluck('column_name')
            ->map(static fn (mixed $column): string => (string) $column)
            ->values()
            ->all();

        return $columns;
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
}
