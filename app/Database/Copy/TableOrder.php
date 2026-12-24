<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Copy;

use Illuminate\Database\Schema\Builder;

/**
 * Sorts tables so a table comes after the tables its foreign keys point to.
 */
final class TableOrder
{
    /**
     * @param  list<string>  $tables
     * @return array{ordered: list<string>, cyclic: list<string>} `cyclic` lists the tables left in a foreign-key cycle, in input order.
     */
    public static function sort(Builder $schema, array $tables): array
    {
        $by_lower = [];

        foreach ($tables as $table) {
            $by_lower[mb_strtolower($table)] = $table;
        }

        $parents = [];

        foreach ($tables as $table) {
            $parents[$table] = [];

            foreach ($schema->getForeignKeys($table) as $foreign_key) {
                $parent = $by_lower[mb_strtolower($foreign_key['foreign_table'])] ?? null;

                if ($parent !== null && $parent !== $table) {
                    $parents[$table][$parent] = true;
                }
            }
        }

        $ordered = [];
        $remaining = $tables;

        do {
            $progress = false;

            foreach ($remaining as $index => $table) {
                if (array_diff_key($parents[$table], array_flip($ordered)) === []) {
                    $ordered[] = $table;
                    unset($remaining[$index]);
                    $progress = true;
                }
            }
        } while ($progress && $remaining !== []);

        return ['ordered' => $ordered, 'cyclic' => array_values($remaining)];
    }
}
