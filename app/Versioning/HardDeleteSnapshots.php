<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;

/**
 * The snapshot sets of the records deleted for good (D17, D55): the set holding the root's `deleted` row, the one with
 * no relation path. Read by the purge of expired snapshots (D35) and by the recovery (D29).
 */
final readonly class HardDeleteSnapshots
{
    /**
     * The snapshot sets written before the limit. The limit is computed in PHP, so the query holds no date arithmetic
     * and reads the same on every database.
     *
     * @return Builder<VersionSet>
     */
    public function expiredBefore(CarbonInterface $limit): Builder
    {
        return $this->snapshots(static fn (QueryBuilder $root): QueryBuilder => $root->where((new Version)->qualifyColumn('created_at'), '<', $limit));
    }

    /**
     * The snapshot set of one record, or null when it has none.
     */
    public function forRoot(string $rootType, string $rootId, string $tableRef): ?VersionSet
    {
        $set = new VersionSet;

        return $this->snapshots()
            ->where($set->qualifyColumn('root_type'), $rootType)
            ->where($set->qualifyColumn('root_id'), $rootId)
            ->where($set->qualifyColumn('root_table_ref'), $tableRef)
            ->latest($set->getQualifiedKeyName())
            ->first();
    }

    /**
     * @param  (callable(QueryBuilder): mixed)|null  $constrainRoot  more conditions on the root's `deleted` row
     * @return Builder<VersionSet>
     */
    private function snapshots(?callable $constrainRoot = null): Builder
    {
        $set = new VersionSet;
        $version = new Version;

        return VersionSet::query()->whereExists(static function (QueryBuilder $root) use ($set, $version, $constrainRoot): void {
            $root->selectRaw('1')
                ->from($version->getTable())
                ->whereColumn($version->qualifyColumn('version_set_id'), $set->getQualifiedKeyName())
                ->where($version->qualifyColumn('change_type'), VersionChangeType::Deleted->value)
                ->whereNull($version->qualifyColumn('relation_path'));

            if ($constrainRoot !== null) {
                $constrainRoot($root);
            }
        });
    }
}
