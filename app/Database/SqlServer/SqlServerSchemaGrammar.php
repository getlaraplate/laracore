<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\SqlServer;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Grammars\SqlServerGrammar;
use Illuminate\Support\Fluent;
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
 *   would add the second path becomes `no action`, the earlier ones keep their action.
 *
 * With `no action` deleting a parent that still has children is refused, so the code that deletes it has to detach or
 * delete the children first.
 */
final class SqlServerSchemaGrammar extends SqlServerGrammar
{
    /**
     * Cascading keys compiled for a blueprint whose statements have not run yet, as `[child, parent, action]`.
     *
     * @var WeakMap<Blueprint, list<array{string, string, string}>>|null
     */
    private ?WeakMap $pending = null;

    /**
     * @param  Fluent<string, mixed>  $command
     */
    #[Override]
    public function compileForeign(Blueprint $blueprint, Fluent $command): string
    {
        $this->pending ??= new WeakMap();
        $pending = $this->pending[$blueprint] ?? [];
        $child = $blueprint->getTable();
        $on = $command->get('on');
        $parent = is_string($on) ? $on : '';
        $existing = null;

        foreach (['onDelete', 'onUpdate'] as $action) {
            $value = $command->get($action);
            $rule = is_string($value) ? mb_strtolower($value) : null;

            if ($rule === null || $rule === 'no action') {
                continue;
            }

            if ($rule === 'restrict') {
                $command[$action] = 'no action';

                continue;
            }

            $existing ??= $this->cascadingKeys();
            $edges = [...$existing, ...array_map(static fn (array $edge): array => [$edge[0], $edge[1]], array_filter($pending, static fn (array $edge): bool => $edge[2] === $action))];

            if ($child === $parent || $this->reaches($edges, $parent, $child)) {
                $command[$action] = 'no action';

                continue;
            }

            $pending[] = [$child, $parent, $action];
        }

        $this->pending[$blueprint] = $pending;

        return parent::compileForeign($blueprint, $command);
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
