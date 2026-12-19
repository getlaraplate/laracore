<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Laraplate\Core\Cache\Labels\CacheLabelInvalidator;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Versioning\Data\CompactionPlan;
use Laraplate\Core\Versioning\Data\CompactionReport;
use Laraplate\Core\Versioning\Exceptions\CompactionRefusedException;

/**
 * Shortens the history of one record at a cut-off revision R (D18, D64). The record's complete anchor at or before R
 * is kept whole and every set before it is deleted. Between the anchor and R, each stream (the root's columns, each
 * locale, each link) keeps one row, its last up to R, rewritten in place with the merged change and marked
 * `compacted_at`; the sets of that stretch left with no row are deleted. The state rebuilt at R and at every later
 * revision does not change; no revision before R can be reverted to any more (D46).
 *
 * The snapshot rewrite, an option, forgets the original values as well: set R is rewritten as the image of the record
 * as of R and stored as a baseline, the record's new anchor, and every set before it is deleted (D64).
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
     * Compacts in one transaction, the record locked, every check done before any write: by a merged diff, or with
     * `$snapshot` by a snapshot rewrite of set R.
     *
     * @param  Model&HasVersions  $root
     *
     * @throws CompactionRefusedException before any write
     */
    public function compact(Model $root, int $cutoff, bool $snapshot = false): CompactionReport
    {
        /** @var CompactionReport $report */
        $report = $root->getConnection()->transaction(function () use ($root, $cutoff, $snapshot): CompactionReport {
            // The lock every writer of the record takes first (D48): no revision is added while the stretch is merged.
            $root->newQueryWithoutScopes()->whereKey($root->getKey())->lockForUpdate()->first();

            $plan = $this->planner->plan($root, $cutoff);

            if ($plan->isEmpty()) {
                return new CompactionReport($cutoff);
            }

            $anchor = $this->anchors->setsOf($root)->whereKey($plan->anchor)->firstOrFail();

            if ($snapshot) {
                [$rewritten, $removed_rows] = $this->rewriteAsImage($root, $plan, $anchor);
                $doomed_sets = $this->setIds($this->anchors->setsOf($root)->where('id', '<', $cutoff));
            } else {
                [$rewritten, $removed_rows] = $this->mergeStretch($root, $plan, $anchor);
                $doomed_sets = [
                    ...$plan->setsBeforeAnchor,
                    ...$this->setIds($this->anchors->setsOf($root)->where('id', '>', $plan->anchor)->where('id', '<=', $cutoff)->whereDoesntHave('versions')),
                ];
            }

            [$removed_sets, $rows_of_removed_sets] = $this->removeSets($root, $doomed_sets);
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

            // Compacted already, with nothing left to merge into it: a second run at the same cut-off changes nothing.
            if ($stretch->count() === 1 && $last->compacted_at !== null) {
                continue;
            }

            $this->rewrite($last, $stretch, $before, $after);
            $rewritten++;
        }

        $removed = $this->deleteRows($root, $doomed);

        // A cut-off at the anchor itself merges nothing; its rows are marked all the same, so the history still says
        // where it was cut (D46).
        $this->versionsOf($root)->where('version_set_id', $plan->cutoff)->whereNull('compacted_at')->update(['compacted_at' => now()]);

        return [$rewritten, $removed];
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
     * Set R rewritten as the image of the record as of R, the record's new anchor (D64): its first row becomes the root's
     * columns, then one row per locale and one per link follow, all complete images marked `compacted_at`; its other
     * rows go. The set is stored as a baseline whose whole is the image.
     *
     * @param  Model&HasVersions  $root
     * @return array{int, int} rows written, rows deleted
     */
    private function rewriteAsImage(Model $root, CompactionPlan $plan, VersionSet $anchor): array
    {
        $image = [];

        foreach ($this->anchors->everyRowFromAnchor($root, $plan->cutoff, $anchor)->groupBy(static fn (Version $row): string => self::streamKey($row)) as $rows) {
            /** @var Collection<int, Version> $rows */
            $state = $rows->reduce(static fn (?array $state, Version $row): ?array => AggregateAnchors::replay($state, $row));
            /** @var Version $first */
            $first = $rows->first();

            if ($state !== null) {
                $image[] = ['relation_path' => $first->relation_path, 'subject_key' => $first->subject_key, 'contents' => $state];
            }
        }

        // As a baseline writes it: the root first, then the translations, then the links.
        usort($image, static fn (array $a, array $b): int => self::imageOrder($a['relation_path']) <=> self::imageOrder($b['relation_path']));

        /** @var Version $template */
        $template = $this->versionsOf($root)->where('version_set_id', $plan->cutoff)->orderBy('sequence')->firstOrFail();
        $removed = $this->versionsOf($root)->where('version_set_id', $plan->cutoff)->whereKeyNot($template->getKey())->delete();
        $sequence = (int) $template->sequence;
        $created_at = $template->created_at;
        $compacted_at = now();

        foreach ($image as $position => $part) {
            $row = $position === 0 ? $template : $template->replicate();
            $row->forceFill([
                'sequence' => $sequence + $position,
                'relation_path' => $part['relation_path'],
                'subject_key' => $part['subject_key'],
                'change_type' => self::imageOrder($part['relation_path']) === 2 ? VersionChangeType::Created : VersionChangeType::Updated,
                'version_strategy' => VersionStrategy::SNAPSHOT,
                'contents' => $part['contents'],
                'original_contents' => [],
                'created_at' => $created_at,
                'compacted_at' => $compacted_at,
            ])->save();
        }

        $this->anchors->setsOf($root)->whereKey($plan->cutoff)->toBase()->update([
            'kind' => VersionSetKind::Baseline->value,
            'baseline_from_sequence' => null,
        ]);

        return [count($image), $removed];
    }

    /**
     * Deletes the sets with their rows. A revert set pointing at one of them keeps a null link (D58).
     *
     * @param  Model&HasVersions  $root
     * @param  list<int>  $sets
     * @return array{int, int} sets deleted, rows deleted with them
     */
    private function removeSets(Model $root, array $sets): array
    {
        $rows = 0;

        foreach (array_chunk($sets, self::CHUNK) as $chunk) {
            $this->anchors->setsOf($root)->whereIn('reverted_from_set_id', $chunk)->toBase()->update(['reverted_from_set_id' => null]);
            $rows += $this->versionsOf($root)->whereIn('version_set_id', $chunk)->delete();
            $this->anchors->setsOf($root)->whereKey($chunk)->delete();
        }

        return [count($sets), $rows];
    }

    /**
     * @param  Builder<VersionSet>  $sets
     * @return list<int>
     */
    private function setIds(Builder $sets): array
    {
        return $sets->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->values()->all();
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
     * Where a stream comes in an image: the root's columns, the translations, the links.
     */
    private static function imageOrder(?string $relationPath): int
    {
        return match ($relationPath) {
            null => 0,
            'translations' => 1,
            default => 2,
        };
    }

    /**
     * One stream of the aggregate: the root's own columns, one locale, or one linked record of one relation.
     */
    private static function streamKey(Version $row): string
    {
        // A key written as 5 by one event and as "5" by another is one subject, as the replay reads it.
        $subject = is_array($row->subject_key)
            ? array_map(static fn (mixed $value): mixed => is_int($value) ? (string) $value : $value, $row->subject_key)
            : $row->subject_key;

        return ($row->relation_path ?? '') . "\0" . json_encode($subject, JSON_THROW_ON_ERROR);
    }
}
