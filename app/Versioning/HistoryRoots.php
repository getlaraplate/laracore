<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\VersionSet;

/**
 * The records the history speaks of, read from the roots of its sets. Only the records that still exist are given: a
 * record deleted for good keeps its snapshot as it is, for the recovery and the purge (D35).
 */
final readonly class HistoryRoots
{
    public const int CHUNK = 500;

    /**
     * The versioned model class a class name or a morph alias names, null when it names none.
     *
     * @return class-string<Model>|null
     */
    public static function versionedClass(string $name): ?string
    {
        $class = Relation::getMorphedModel($name) ?? $name;

        if (! class_exists($class) || ! is_a($class, Model::class, true) || ! in_array(HasVersions::class, class_uses_recursive($class), true)) {
            return null;
        }

        return $class;
    }

    /**
     * Calls `$callback` with each live record that has a history, in the order of its type and key, narrowed to one
     * model class and one key when given. The list of roots is paged: a callback must not remove every set of a root.
     *
     * @param  class-string<Model>|null  $class
     * @param  Closure(Model): void  $callback
     */
    public function eachLiveRecord(?string $class, ?string $id, Closure $callback): void
    {
        VersionSet::query()->toBase()
            ->select(['root_type', 'root_id', 'root_table_ref'])
            ->distinct()
            ->whereNotNull('root_id')
            ->when($class !== null, static fn (QueryBuilder $query): QueryBuilder => $query->where('root_type', (new $class)->getMorphClass()))
            ->when($id !== null, static fn (QueryBuilder $query): QueryBuilder => $query->where('root_id', $id))
            ->orderBy('root_type')
            ->orderBy('root_id')
            ->orderBy('root_table_ref')
            ->chunk(self::CHUNK, static function (Collection $roots) use ($callback): void {
                foreach ($roots as $root) {
                    $record = self::liveRecord($root->root_type ?? null, $root->root_id ?? null, $root->root_table_ref ?? null);

                    if ($record instanceof Model) {
                        $callback($record);
                    }
                }
            });
    }

    private static function liveRecord(mixed $type, mixed $id, mixed $table): ?Model
    {
        if (! is_string($type) || (! is_string($id) && ! is_int($id))) {
            return null;
        }

        $class = self::versionedClass($type);

        if ($class === null) {
            return null;
        }

        $prototype = new $class;

        if (is_string($table) && $table !== '') {
            $prototype->setTable($table);
        }

        $record = $prototype->newQueryWithoutScopes()->find($id);

        return $record instanceof Model ? $record : null;
    }
}
