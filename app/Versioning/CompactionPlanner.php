<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Enums\VersionCaptureQuality;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Versioning\Data\CompactionPlan;
use Laraplate\Core\Versioning\Exceptions\CompactionRefusedException;

/**
 * Decides, before any write, whether the history of one record may be compacted at a cut-off revision, and what the
 * compaction touches (D18): the record's complete anchor at or before the cut-off is kept whole, the sets before it go,
 * the sets after it up to the cut-off are merged. Only a stretch captured atomically (D59) and written in one schema
 * epoch is merged; a record deleted for good keeps its snapshot as it is (D35). Reads only.
 */
final readonly class CompactionPlanner
{
    public function __construct(private AggregateAnchors $anchors) {}

    /**
     * @param  Model&HasVersions  $root
     *
     * @throws CompactionRefusedException
     */
    public function plan(Model $root, int $cutoff): CompactionPlan
    {
        throw_unless($this->anchors->setsOf($root)->whereKey($cutoff)->exists(), new CompactionRefusedException(CompactionRefusedException::NOT_A_REVISION_OF_THIS_RECORD));
        throw_if($this->isDeletedForGood($root), new CompactionRefusedException(CompactionRefusedException::DELETED_RECORD));

        $anchor = $this->anchors->latestBaselineAtOrBefore($root, $cutoff);

        throw_unless($anchor instanceof VersionSet, new CompactionRefusedException(CompactionRefusedException::NO_ANCHOR));

        $anchor_id = (int) $anchor->getKey();

        /** @var list<int> $not_atomic */
        $not_atomic = $this->anchors->setsOf($root)
            ->where('id', '>', $anchor_id)
            ->where('id', '<=', $cutoff)
            ->where('capture', '!=', VersionCaptureQuality::Atomic)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        throw_if($not_atomic !== [], new CompactionRefusedException(CompactionRefusedException::NOT_ATOMIC, $not_atomic));

        $anchor_epoch = $this->anchors->epochOf($root, $anchor_id);

        throw_if(
            $anchor_epoch !== null && $root->versions()->reorder()
                ->where('version_set_id', '>', $anchor_id)
                ->where('version_set_id', '<=', $cutoff)
                ->whereNotNull('epoch_id')
                ->where('epoch_id', '!=', $anchor_epoch)
                ->exists(),
            new CompactionRefusedException(CompactionRefusedException::EPOCH_CHANGED),
        );

        return new CompactionPlan(
            cutoff: $cutoff,
            anchor: $anchor_id,
            setsBeforeAnchor: $this->setIds($root, '<', $anchor_id),
            stretch: $this->setIds($root, '>', $anchor_id, $cutoff),
        );
    }

    /**
     * @param  Model&HasVersions  $root
     * @return list<int>
     */
    private function setIds(Model $root, string $operator, int $from, ?int $upTo = null): array
    {
        return $this->anchors->setsOf($root)
            ->where('id', $operator, $from)
            ->when($upTo !== null, static fn (Builder $query): Builder => $query->where('id', '<=', $upTo))
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * A record gone from its table, or whose history ends in the tombstone of a hard delete (D54).
     *
     * @param  Model&HasVersions  $root
     */
    private function isDeletedForGood(Model $root): bool
    {
        return ! $root->newQueryWithoutScopes()->whereKey($root->getKey())->exists()
            || $root->versions()->reorder()->whereNull('relation_path')->where('change_type', VersionChangeType::Deleted)->exists();
    }
}
