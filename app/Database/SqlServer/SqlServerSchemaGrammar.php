<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\SqlServer;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SqlServerGrammar;
use Illuminate\Support\Fluent;
use LogicException;
use Override;
use WeakMap;

/**
 * Referential rules SQL Server does not accept as other engines do.
 *
 * - It has no `restrict`: Laravel passes `restrictOnDelete()` and `restrictOnUpdate()` through as they are, so a
 *   migration that uses them fails with a syntax error. `no action` is the same rule here, the statement is refused
 *   when a child row exists.
 * - It refuses a cascading action (`cascade`, `set null`, `set default`) that reaches a table by more than one path,
 *   or that closes a cycle: "may cause cycles or multiple cascade paths". That covers a key to the table itself, the
 *   two columns of a closure table, and a table reached both directly and through another table. The key that
 *   would add the second path is emulated (see {@see ForeignKeyEmulation}): a disabled key plus triggers that delete
 *   or null the children, so it behaves like on the other engines. The earlier keys keep their real action.
 * - A self-referencing `cascade` cannot be emulated without `recursive_triggers`, so it is refused with a
 *   `LogicException`; a self-referencing `set null` is emulated.
 */
final class SqlServerSchemaGrammar extends SqlServerGrammar
{
    /**
     * Cascading keys compiled for a blueprint whose statements have not run yet, as `[command id, child, parent, action]`.
     * Compiling the same blueprint again starts over at the first key it already holds.
     *
     * @var WeakMap<Blueprint, list<array{int, string, string, string}>>|null
     */
    private ?WeakMap $pending = null;

    /**
     * @param  Fluent<string, mixed>  $command
     * @return string|list<string>
     */
    #[Override]
    public function compileForeign(Blueprint $blueprint, Fluent $command): string|array
    {
        $this->pending ??= new WeakMap();
        $pending = $this->pending[$blueprint] ?? [];
        $id = spl_object_id($command);

        foreach ($pending as $position => $edge) {
            if ($edge[0] === $id) {
                $pending = array_slice($pending, 0, $position);

                break;
            }
        }

        // The command of the blueprint is never changed: it is compiled again if the blueprint is.
        $compiled = clone $command;
        $child = $blueprint->getTable();
        $on = $command->get('on');
        $parent = is_string($on) ? $on : '';
        $existing = null;
        $emulated = null;

        foreach (['onDelete', 'onUpdate'] as $action) {
            $value = $command->get($action);
            $rule = is_string($value) ? mb_strtolower($value) : null;

            if ($rule === null || $rule === 'no action') {
                continue;
            }

            if ($rule === 'restrict') {
                $compiled[$action] = 'no action';

                continue;
            }

            $key = is_string($command->get('index')) ? $command->get('index') : '';

            if ($child === $parent && $rule === 'cascade' && $action === 'onDelete') {
                throw new LogicException(sprintf('The foreign key %s on %s cascades to its own table, which SQL Server would need recursive_triggers to emulate.', $key, $child));
            }

            $existing ??= $this->cascadingKeys();
            $edges = [...$existing, ...array_map(static fn (array $edge): array => [$edge[1], $edge[2]], array_filter($pending, static fn (array $edge): bool => $edge[3] === $action))];

            if ($child === $parent || $this->reaches($edges, $parent, $child)) {
                if ($action === 'onUpdate') {
                    throw new LogicException(sprintf('The foreign key %s on %s has a cascading on update SQL Server refuses, and only delete actions are emulated.', $key, $child));
                }

                $emulated = $rule;
                $compiled[$action] = 'no action';

                continue;
            }

            $pending[] = [$id, $child, $parent, $action];
        }

        $update = $command->get('onUpdate');

        if ($emulated !== null && is_string($update) && in_array(mb_strtolower($update), ['cascade', 'set null', 'set default'], true)) {
            throw new LogicException(sprintf('The foreign key %s on %s is emulated for its delete action, and the %s on update it declares would be lost: only delete actions are emulated.', is_string($command->get('index')) ? $command->get('index') : '', $child, mb_strtolower($update)));
        }

        $this->pending[$blueprint] = $pending;

        $key_sql = parent::compileForeign($blueprint, $compiled);

        if ($emulated !== null) {
            return ForeignKeyEmulation::statements($this, $blueprint, $command, $emulated, $key_sql);
        }

        return $key_sql;
    }

    /**
     * The triggers are dropped in the same batch as the key; nothing happens for a key that was never emulated.
     *
     * @param  Fluent<string, mixed>  $command
     */
    #[Override]
    public function compileDropForeign(Blueprint $blueprint, Fluent $command): string
    {
        $index = $command->get('index');
        $names = ForeignKeyEmulation::triggerNames(is_string($index) ? $index : '');

        return $this->dropTriggers(array_values($names)) . parent::compileDropForeign($blueprint, $command);
    }

    /**
     * @param  Fluent<string, mixed>  $command
     */
    #[Override]
    public function compileDrop(Blueprint $blueprint, Fluent $command): string
    {
        return $this->dropTriggers($this->parentTriggers($blueprint)) . parent::compileDrop($blueprint, $command);
    }

    /**
     * @param  Fluent<string, mixed>  $command
     */
    #[Override]
    public function compileDropIfExists(Blueprint $blueprint, Fluent $command): string
    {
        return $this->dropTriggers($this->parentTriggers($blueprint)) . parent::compileDropIfExists($blueprint, $command);
    }

    /**
     * The trigger bodies name the tables and the columns as text, so a rename would leave them pointing at nothing and
     * the next delete on the parent would fail with error 208, inside a transaction the trigger error has lost.
     *
     * @param  Fluent<string, mixed>  $command
     */
    #[Override]
    public function compileRename(Blueprint $blueprint, Fluent $command): string
    {
        $keys = array_map(static fn (array $key): string => $key['name'], $this->emulatedKeys($blueprint->getTable()));

        if ($keys !== []) {
            throw new LogicException(sprintf('The table %s cannot be renamed: the emulated foreign key(s) %s name it in their triggers. Drop the foreign key, rename the table and add it back.', $blueprint->getTable(), implode(', ', $keys)));
        }

        return parent::compileRename($blueprint, $command);
    }

    /**
     * @param  Fluent<string, mixed>  $command
     * @return string|list<string>
     */
    #[Override]
    public function compileRenameColumn(Blueprint $blueprint, Fluent $command): string|array
    {
        $table = $blueprint->getTable();
        $from = $command->get('from');
        $column = is_string($from) ? $from : '';
        $keys = [];

        foreach ($this->emulatedKeys($table) as $key) {
            if (($key['child'] === $table && $key['child_column'] === $column) || ($key['parent'] === $table && $key['parent_column'] === $column)) {
                $keys[$key['name']] = $key['name'];
            }
        }

        if ($keys !== []) {
            throw new LogicException(sprintf('The column %s of %s cannot be renamed: the emulated foreign key(s) %s name it in their triggers. Drop the foreign key, rename the column and add it back.', $column, $table, implode(', ', $keys)));
        }

        return parent::compileRenameColumn($blueprint, $command);
    }

    /**
     * Laravel's statement re-checks every key of every table, which would enforce the emulated keys again, so the keys
     * whose `_ck` trigger exists are disabled again right after it, in the same batch.
     */
    #[Override]
    public function compileEnableForeignKeyConstraints(): string
    {
        $sql = parent::compileEnableForeignKeyConstraints();

        $triggers = [];

        foreach ($this->connection->select('select name from sys.triggers') as $row) {
            $name = ((array) $row)['name'] ?? null;

            if (is_string($name)) {
                $triggers[$name] = true;
            }
        }

        if ($triggers === []) {
            return $sql;
        }

        $keys = $this->connection->select(
            'select schema_name(schema_id) as [schema], object_name(parent_object_id) as child, name from sys.foreign_keys',
        );

        foreach ($keys as $row) {
            $row = (array) $row;
            $schema = $row['schema'] ?? null;
            $child = $row['child'] ?? null;
            $name = $row['name'] ?? null;

            if (is_string($schema) && is_string($child) && is_string($name) && isset($triggers[ForeignKeyEmulation::triggerNames($name)['check']])) {
                $sql = mb_rtrim($sql, ';') . sprintf('; alter table %s.%s nocheck constraint %s;', $this->wrap($schema), $this->wrap($child), $this->wrap($name));
            }
        }

        return $sql;
    }

    /**
     * The emulated keys the table owns or is referenced by: disabled keys whose `_ck` trigger exists, one row per column.
     *
     * @return list<array{name: string, child: string, parent: string, child_column: string, parent_column: string}>
     */
    private function emulatedKeys(string $table): array
    {
        $object = $this->connection->getTablePrefix() . $table;
        $rows = $this->connection->select(
            'select fk.name as name, object_name(fk.parent_object_id) as child, object_name(fk.referenced_object_id) as parent, '
            . 'col_name(fkc.parent_object_id, fkc.parent_column_id) as child_column, col_name(fkc.referenced_object_id, fkc.referenced_column_id) as parent_column '
            . 'from sys.foreign_keys as fk inner join sys.foreign_key_columns as fkc on fkc.constraint_object_id = fk.object_id '
            . 'where fk.is_disabled = 1 and (fk.parent_object_id = object_id(?) or fk.referenced_object_id = object_id(?))',
            [$object, $object],
        );

        if ($rows === []) {
            return [];
        }

        $triggers = [];

        foreach ($this->connection->select('select name from sys.triggers') as $row) {
            $name = ((array) $row)['name'] ?? null;

            if (is_string($name)) {
                $triggers[$name] = true;
            }
        }

        $keys = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $name = $row['name'] ?? null;
            $child = $row['child'] ?? null;
            $parent = $row['parent'] ?? null;
            $child_column = $row['child_column'] ?? null;
            $parent_column = $row['parent_column'] ?? null;

            if (is_string($name) && is_string($child) && is_string($parent) && is_string($child_column) && is_string($parent_column) && isset($triggers[ForeignKeyEmulation::triggerNames($name)['check']])) {
                $keys[] = ['name' => $name, 'child' => $child, 'parent' => $parent, 'child_column' => $child_column, 'parent_column' => $parent_column];
            }
        }

        return $keys;
    }

    /**
     * The delete triggers that live on the parents of the emulated keys of the table: they go with the table,
     * or the next delete on a parent would fail on a missing child table.
     *
     * @return list<string>
     */
    private function parentTriggers(Blueprint $blueprint): array
    {
        $rows = $this->connection->select(
            'select name from sys.foreign_keys where parent_object_id = object_id(?)',
            [$this->connection->getTablePrefix() . $blueprint->getTable()],
        );

        $triggers = [];

        foreach ($rows as $row) {
            $name = ((array) $row)['name'] ?? null;

            if (is_string($name)) {
                $triggers[] = ForeignKeyEmulation::triggerNames($name)['delete'];
            }
        }

        return $triggers;
    }

    /**
     * @param  list<string>  $triggers
     * @return string The statement that drops them, ready to precede another one in a batch; empty without triggers.
     */
    private function dropTriggers(array $triggers): string
    {
        return $triggers === [] ? '' : 'drop trigger if exists ' . implode(', ', array_map(fn (string $name): string => $this->wrap($name), $triggers)) . '; ';
    }

    /**
     * Whether adding a cascading key from `$parent` to `$child` would give some table two paths to `$child`
     * or close a cycle, given the cascading keys that exist.
     *
     * @param  list<array{string, string}>  $edges  `[child, parent]` of every cascading key.
     */
    private function reaches(array $edges, string $parent, string $child): bool
    {
        // The tables whose delete already reaches `$parent`, and `$parent` itself: after the new key they reach `$child` too.
        $roots = $this->ancestors($edges, $parent) + [$parent => true];

        // `$child` among them is a cycle; one that already reaches `$child` would get a second path.
        return isset($roots[$child]) || array_intersect_key($roots, $this->ancestors($edges, $child)) !== [];
    }

    /**
     * @param  list<array{string, string}>  $edges
     * @return array<string, true>
     */
    private function ancestors(array $edges, string $table): array
    {
        $found = [];
        $queue = [$table];

        while ($queue !== []) {
            $current = array_pop($queue);

            foreach ($edges as [$child, $parent]) {
                if ($child === $current && ! isset($found[$parent])) {
                    $found[$parent] = true;
                    $queue[] = $parent;
                }
            }
        }

        return $found;
    }

    /**
     * The cascading keys already in the database, as `[child, parent]`.
     *
     * @return list<array{string, string}>
     */
    private function cascadingKeys(): array
    {
        $rows = $this->connection->select(
            'select object_name(parent_object_id) as child, object_name(referenced_object_id) as parent from sys.foreign_keys where delete_referential_action <> 0 or update_referential_action <> 0',
        );

        $keys = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $child = $row['child'] ?? null;
            $parent = $row['parent'] ?? null;

            if (is_string($child) && is_string($parent)) {
                $keys[] = [$child, $parent];
            }
        }

        return $keys;
    }
}
