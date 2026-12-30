<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Copy;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;
use Laraplate\Core\Support\Db2Drivers;
use RuntimeException;
use Throwable;

/**
 * Copies the rows of one table from the source connection to the target one, in chunks.
 *
 * Only columns present on both sides move, and never a generated one. Spatial points travel as text and are rebuilt on the target.
 */
final readonly class TableCopier
{
    private const array GEOMETRY_TYPES = ['geometry', 'point'];

    private const array TEXT_POINT_FAMILIES = ['mysql', 'mariadb', 'pgsql'];

    public function __construct(
        private Connection $source,
        private Connection $target,
        private ValueConverter $converter,
        private int $chunk,
    ) {}

    /**
     * @return int The number of rows written.
     */
    public function copy(string $table): int
    {
        $source_schema = $this->source->getSchemaBuilder();
        $target_types = [];
        $target_names = [];
        $identity_columns = [];

        foreach ($this->target->getSchemaBuilder()->getColumns($table) as $column) {
            // A generated column is computed by the engine and refuses an explicit value.
            if ($column['generation'] !== null) {
                continue;
            }

            if ($column['auto_increment']) {
                $identity_columns[] = $column['name'];
            }

            $target_names[mb_strtolower($column['name'])] = $column['name'];
            $target_types[$column['name']] = mb_strtolower($column['type_name']);
        }

        $columns = [];
        $points = [];
        $uuids = [];

        foreach ($source_schema->getColumns($table) as $column) {
            $target_name = $target_names[mb_strtolower($column['name'])] ?? null;

            if ($target_name === null) {
                continue;
            }

            if (in_array(mb_strtolower($column['type_name']), self::GEOMETRY_TYPES, true)) {
                if (! in_array(Db2Drivers::family($this->source->getDriverName()), self::TEXT_POINT_FAMILIES, true)) {
                    continue;
                }

                $points[$column['name']] = $target_name;
            }

            // SQL Server hands a uniqueidentifier back in upper case, whatever case it was written in.
            if (mb_strtolower($column['type_name']) === 'uniqueidentifier') {
                $uuids[] = $column['name'];
            }

            $columns[$column['name']] = $target_name;
        }

        if ($columns === []) {
            return 0;
        }

        $primary_key = $this->singlePrimaryKey($table, $columns);
        // Oracle and Db2 build a multi-row insert as a union of selects, which fails when a LOB column is null in one row
        // and filled in another (ORA-01790): they take one row per statement.
        // SQL Server takes at most 1000 rows in one VALUES list and 2100 bound values in one statement.
        $per_insert = match ($this->converter->family()) {
            'oracle', 'db2' => 1,
            'sqlsrv' => max(1, min($this->chunk, 1000, intdiv(2000, count($columns)))),
            default => max(1, min($this->chunk, intdiv(60000, count($columns)))),
        };
        // SQL Server refuses a value for an identity column unless the session asks to give it, one table at a time.
        $explicit_identity = $this->converter->family() === 'sqlsrv' && array_intersect($identity_columns, $columns) !== [];
        $written = 0;
        $chunk_number = 0;

        if ($explicit_identity) {
            $this->identityInsert($table, 'ON');
        }

        try {
            foreach ($this->readChunks($table, $columns, $points, $primary_key) as $chunk) {
                $rows = $this->lowerCased($chunk, $uuids);
                $chunk_number++;

                try {
                    $this->target->transaction(function () use ($table, $rows, $columns, $points, $target_types, $per_insert): void {
                        foreach (array_chunk($rows, $per_insert) as $batch) {
                            $this->target->table($table)->insert(
                                array_map(fn (array $row): array => $this->prepare($row, $columns, $points, $target_types), $batch),
                            );
                        }
                    });
                } catch (Throwable $e) {
                    throw new RuntimeException(
                        sprintf('Table %s, chunk %d: %s', $table, $chunk_number, self::withoutBindings(($e->getPrevious() ?? $e)->getMessage())),
                        previous: $e,
                    );
                }

                $written += count($rows);
            }
        } finally {
            if ($explicit_identity) {
                $this->identityInsert($table, 'OFF');
            }
        }

        return $written;
    }

    /**
     * Some drivers append the bound values to their error text; the message keeps what the database said, not the data.
     */
    private static function withoutBindings(string $message): string
    {
        $position = mb_strpos($message, 'Bindings');

        return mb_substr(mb_trim($message), 0, $position === false ? 400 : $position);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $uuids  The columns to lower-case, by source name.
     * @return list<array<string, mixed>>
     */
    private function lowerCased(array $rows, array $uuids): array
    {
        if ($uuids === []) {
            return $rows;
        }

        return array_map(static function (array $row) use ($uuids): array {
            foreach ($uuids as $column) {
                if (is_string($row[$column] ?? null)) {
                    $row[$column] = mb_strtolower($row[$column]);
                }
            }

            return $row;
        }, $rows);
    }

    /**
     * The statement goes through `exec`: a prepared one would scope the setting to itself.
     */
    private function identityInsert(string $table, string $state): void
    {
        $this->target->getPdo()->exec('SET IDENTITY_INSERT ' . $this->target->getQueryGrammar()->wrapTable($table) . ' ' . $state);
    }

    /**
     * @param  array<string, string>  $columns  Target column name by source column name.
     * @param  array<string, string>  $points  The spatial columns among them, same shape.
     * @return iterable<list<array<string, mixed>>>
     */
    private function readChunks(string $table, array $columns, array $points, ?string $primary_key): iterable
    {
        $grammar = $this->source->getQueryGrammar();
        $select = [];

        foreach (array_keys($columns) as $name) {
            $select[] = isset($points[$name])
                ? $this->source->raw('ST_AsText(' . $grammar->wrap($name) . ') as ' . $grammar->wrap($name))
                : $name;
        }

        if ($primary_key === null) {
            foreach ($this->source->table($table)->select($select)->cursor()->chunk($this->chunk) as $rows) {
                yield array_values($rows->map(static fn (object $row): array => (array) $row)->all());
            }

            return;
        }

        $last = null;

        do {
            $query = $this->source->table($table)->select($select)->orderBy($primary_key)->limit($this->chunk);

            if ($last !== null) {
                $query->where($primary_key, '>', $last);
            }

            $rows = array_values($query->get()->map(static fn (object $row): array => (array) $row)->all());

            if ($rows === []) {
                return;
            }

            $last = $rows[array_key_last($rows)][$primary_key];

            yield $rows;
        } while ($this->chunk === count($rows));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $columns
     * @param  array<string, string>  $points
     * @param  array<string, string>  $target_types
     * @return array<string, mixed>
     */
    private function prepare(array $row, array $columns, array $points, array $target_types): array
    {
        $prepared = [];

        foreach ($columns as $source_name => $target_name) {
            $value = $row[$source_name] ?? null;

            $prepared[$target_name] = isset($points[$source_name])
                ? $this->pointExpression($value)
                : $this->converter->convert($value, $target_types[$target_name] ?? '');
        }

        return $prepared;
    }

    private function pointExpression(mixed $text): mixed
    {
        if (! is_string($text) || $text === '') {
            return null;
        }

        $quoted = $this->target->getPdo()->quote($text);

        return new Expression(match ($this->converter->family()) {
            'pgsql' => "ST_GeomFromText({$quoted}, 4326)",
            default => "ST_GeomFromText({$quoted})",
        });
    }

    /**
     * @param  array<string, string>  $columns
     */
    private function singlePrimaryKey(string $table, array $columns): ?string
    {
        foreach ($this->source->getSchemaBuilder()->getIndexes($table) as $index) {
            if ($index['primary'] && count($index['columns']) === 1 && isset($columns[$index['columns'][0]])) {
                return $index['columns'][0];
            }
        }

        return null;
    }
}
