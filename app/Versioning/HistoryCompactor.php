<?php

declare(strict_types=1);

namespace Modules\Core\Versioning;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Modules\Core\Cache\Labels\CacheLabelInvalidator;
use Modules\Core\Enums\VersionChangeType;
use Modules\Core\Enums\VersionStrategy;
use Modules\Core\Models\Concerns\HasVersions;
use Modules\Core\Models\Version;
use Modules\Core\Models\VersionSet;
use Modules\Core\Versioning\Data\CompactionPlan;
use Modules\Core\Versioning\Data\CompactionReport;
use Modules\Core\Versioning\Exceptions\CompactionRefusedException;

/**
 * Shortens the history of one record at a cut-off revision R (D18, D64). The record's complete anchor at or before R
 * is kept whole and every set before it is deleted. Between the anchor and R, each stream (the root's columns, each
 * locale, each link) keeps one row, its last up to R, rewritten in place with the merged change and marked
 * `compacted_at`; the sets of that stretch left with no row are deleted. The state rebuilt at R and at every later
 * revision does not change; no revision before R can be reverted to any more (D46).
 */
final readonly class HistoryCompactor
{
    /**
     * Ids deleted per statement, well below the bound parameters every supported database accepts.
     */
    private const int CHUNK = 500;

    public function __construct(
        private CompactionPlanner $planner,
        private AggregateAnchors $anchors,
        private CacheLabelInvalidator $invalidator,
    ) {}

    /**
     * Compacts in one transaction, the record locked, every check done before any write.
     *
     * @param  Model&HasVersions  $root
     *
     * @throws CompactionRefusedException before any write
     */
    public function compact(Model $root, int $cutoff): CompactionReport
    {
        /** @var CompactionReport $report */
        $report = $root->getConnection()->transaction(function () use ($root, $cutoff): CompactionReport {
            // The lock every writer of the record takes first (D48): no revision is added while the stretch is merged.
            $root->newQueryWithoutScopes()->whereKey($root->getKey())->lockForUpdate()->first();

            $plan = $this->planner->plan($root, $cutoff);

            if ($plan->isEmpty()) {
                return new CompactionReport($cutoff);
            }

            $anchor = $this->anchors->setsOf($root)->whereKey($plan->anchor)->firstOrFail();
            [$rewritten, $removed_rows] = $this->mergeStretch($root, $plan, $anchor);
            [$removed_sets, $rows_of_removed_sets] = $this->removeSets($root, $plan);
            // The deletes fire no model event: whatever was read from the history goes, once the transaction commits.
            $this->invalidator->flushTables([(new Version)->getTable(), (new VersionSet)->getTable()], $root);

            return new CompactionReport($cutoff, $removed_sets, $removed_rows + $rows_of_removed_sets, $rewritten);
        });

        return $report;
    }

    /**
     * Rewrites the last row of each stream of the stretch with the stream's merged change and deletes its other rows.
     *
     * @param  Model&HasVersions  $root
     * @return array{int, int} rows rewritten, rows deleted
     */
    private function mergeStretch(Model $root, CompactionPlan $plan, VersionSet $anchor): array
    {
        $anchor_id = (int) $anchor->getKey();
        $streams = $this->anchors->everyRowFromAnchor($root, $plan->cutoff, $anchor)
            ->groupBy(static fn (Version $row): string => self::streamKey($row));
        $rewritten = 0;
        $doomed = [];

        foreach ($streams as $rows) {
            /** @var Collection<int, Version> $rows */
            $in_anchor = $rows->filter(static fn (Version $row): bool => (int) $row->version_set_id === $anchor_id)->values();
            $stretch = $rows->filter(static fn (Version $row): bool => (int) $row->version_set_id > $anchor_id)->values();

            if ($stretch->isEmpty()) {
                continue;
            }

            $before = $in_anchor->reduce(static fn (?array $state, Version $row): ?array => AggregateAnchors::replay($state, $row));
            $after = $stretch->reduce(static fn (?array $state, Version $row): ?array => AggregateAnchors::replay($state, $row), $before);
            /** @var Version $last */
            $last = $stretch->last();

            foreach ($stretch as $row) {
                if ($row !== $last) {
                    $doomed[] = $row->getKey();
                }
            }

            if ($before === null && $after === null && (int) $last->version_set_id !== $plan->cutoff) {
                // Created and gone again inside the stretch: nothing of it is left to rebuild. In set R the last row
                // stays, so the cut-off revision survives the compaction.
                $doomed[] = $last->getKey();

                continue;
            }

            $this->rewrite($last, $stretch, $before, $after);
            $rewritten++;
        }

        return [$rewritten, $this->deleteRows($root, $doomed)];
    }

    /**
     * The merged row of a stream: the removal as written when the stream is absent at R, a creation when it was absent
     * at the anchor, the whole image when the stretch holds a complete image or a removal, the changed values otherwise: the
     * latest of each in `contents`, the earliest in `original_contents`.
     *
     * @param  Collection<int, Version>  $stretch
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    private function rewrite(Version $last, Collection $stretch, ?array $before, ?array $after): void
    {
        $original = [];

        foreach ($stretch as $row) {
            foreach (is_array($row->original_contents) ? $row->original_contents : [] as $column => $value) {
                if (! array_key_exists($column, $original)) {
                    $original[$column] = $value;
                }
            }
        }

        $whole = $stretch->contains(static fn (Version $row): bool => $row->getStoredVersionStrategy() === VersionStrategy::SNAPSHOT
            || in_array($row->change_type, [VersionChangeType::Created, VersionChangeType::Deleted], true));

        $attributes = match (true) {
            // Gone at R: the removal stays as it was written.
            $after === null => [],
            $before === null => ['change_type' => VersionChangeType::Created, 'version_strategy' => VersionStrategy::SNAPSHOT, 'contents' => $after, 'original_contents' => []],
            $whole => ['version_strategy' => VersionStrategy::SNAPSHOT, 'contents' => $after, 'original_contents' => $original],
            default => [
                'version_strategy' => VersionStrategy::DIFF,
                'contents' => $stretch->reduce(static fn (array $merged, Version $row): array => array_merge($merged, is_array($row->contents) ? $row->contents : []), []),
                'original_contents' => $original,
            ],
        };

        $last->forceFill([...$attributes, 'compacted_at' => now()])->save();
    }

    /**
     * Deletes the sets of the stretch left with no row and every set before the anchor, with their rows. A revert set
     * pointing at one of them keeps a null link (D58).
     *
     * @param  Model&HasVersions  $root
     * @return array{int, int} sets deleted, rows deleted with them
     */
    private function removeSets(Model $root, CompactionPlan $plan): array
    {
        $empty = $this->anchors->setsOf($root)
            ->whereIn('id', $plan->stretch)
            ->whereDoesntHave('versions')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        $sets = [...$plan->setsBeforeAnchor, ...$empty];
        $rows = 0;

        foreach (array_chunk($sets, self::CHUNK) as $chunk) {
            $this->anchors->setsOf($root)->whereIn('reverted_from_set_id', $chunk)->toBase()->update(['reverted_from_set_id' => null]);
            $rows += $this->versionsOf($root)->whereIn('version_set_id', $chunk)->delete();
            $this->anchors->setsOf($root)->whereKey($chunk)->delete();
        }

        return [count($sets), $rows];
    }

    /**
     * @param  Model&HasVersions  $root
     * @param  list<int|string>  $ids
     */
    private function deleteRows(Model $root, array $ids): int
    {
        $deleted = 0;

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $deleted += $this->versionsOf($root)->whereKey($chunk)->delete();
        }

        return $deleted;
    }

    /**
     * @param  Model&HasVersions  $root
     * @return Builder<Version>
     */
    private function versionsOf(Model $root): Builder
    {
        return $root->versions()->getQuery()->without('versionable')->reorder();
    }

    /**
     * One stream of the aggregate: the root's own columns, one locale, or one linked record of one relation.
     */
    private static function streamKey(Version $row): string
    {
        return ($row->relation_path ?? '') . "\0" . json_encode($row->subject_key, JSON_THROW_ON_ERROR);
    }
}
