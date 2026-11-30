<?php

declare(strict_types=1);

namespace Modules\Core\Versioning;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Modules\Core\Enums\VersionCaptureQuality;
use Modules\Core\Enums\VersionSetKind;
use Modules\Core\Models\Concerns\HasVersions;
use Modules\Core\Models\Version;
use Modules\Core\Models\VersionSet;
use Modules\Core\Versioning\Data\VersionSetRoot;

/**
 * Where the history of one record can be read from: its sets, its complete anchors (D45, D47, D53), and the rows of a
 * stream replayed from an anchor. The revert (D56) and the compaction (D18) read the history the same way.
 */
final readonly class AggregateAnchors
{
    /**
     * The version sets of the record: same root class, key and table.
     *
     * @param  Model&HasVersions  $root
     * @return Builder<VersionSet>
     */
    public function setsOf(Model $root): Builder
    {
        $root_ref = VersionSetRoot::forModel($root);
        $version_set = new VersionSet;
        $version_set->setConnection($root_ref->connectionName());

        return $version_set->newQuery()
            ->where('root_type', $root_ref->type())
            ->where('root_id', $root_ref->id())
            ->where('root_table_ref', $root_ref->tableName());
    }

    /**
     * The latest complete anchor of the record at or before the revision, in the same schema epoch as the revision:
     * its creation or a whole-aggregate baseline, captured atomically (D45, D47). Null when there is none, or when the
     * schema changed between it and the revision.
     *
     * @param  Model&HasVersions  $root
     */
    public function anchorAtOrBefore(Model $root, int $revision): ?VersionSet
    {
        $anchor = $this->latestBaselineAtOrBefore($root, $revision);

        if (! $anchor instanceof VersionSet) {
            return null;
        }

        $anchor_epoch = $this->epochOf($root, (int) $anchor->getKey());
        $revision_epoch = $this->epochOf($root, $revision);

        return $anchor_epoch !== null && $revision_epoch !== null && $anchor_epoch !== $revision_epoch ? null : $anchor;
    }

    /**
     * The latest baseline of the record captured atomically at or before the revision, whatever its epoch.
     *
     * @param  Model&HasVersions  $root
     */
    public function latestBaselineAtOrBefore(Model $root, int $revision): ?VersionSet
    {
        $anchor = $this->setsOf($root)
            ->where('kind', VersionSetKind::Baseline)
            ->where('capture', VersionCaptureQuality::Atomic)
            ->where('id', '<=', $revision)
            ->orderByDesc('id')
            ->first();

        return $anchor instanceof VersionSet ? $anchor : null;
    }

    /**
     * The schema epoch the record's rows of the set were written in, null when the set holds none of them.
     *
     * @param  Model&HasVersions  $root
     */
    public function epochOf(Model $root, int $setId): ?int
    {
        $epoch = $root->versions()->reorder()->where('version_set_id', $setId)->max('epoch_id');

        return is_numeric($epoch) ? (int) $epoch : null;
    }

    /**
     * The rows of one stream of the record from its anchor up to the revision, in revision order: the root's own
     * columns when the path is null, the translations or one relation otherwise. In a baseline set only the image
     * counts: the set's own rows came before it.
     *
     * @param  Model&HasVersions  $root
     * @return Collection<int, Version>
     */
    public function rowsFromAnchor(Model $root, ?string $relationPath, int $revision, VersionSet $anchor): Collection
    {
        return $this->fromAnchor($root, $revision, $anchor)
            ->when(
                $relationPath === null,
                static fn (Builder $query): Builder => $query->whereNull('relation_path'),
                static fn (Builder $query): Builder => $query->where('relation_path', $relationPath),
            )
            ->get();
    }

    /**
     * The rows of every stream of the record from its anchor up to the revision, in revision order, the anchor's
     * image only for the anchor itself.
     *
     * @param  Model&HasVersions  $root
     * @return Collection<int, Version>
     */
    public function everyRowFromAnchor(Model $root, int $revision, VersionSet $anchor): Collection
    {
        return $this->fromAnchor($root, $revision, $anchor)->get();
    }

    /**
     * @param  Model&HasVersions  $root
     * @return Builder<Version>
     */
    private function fromAnchor(Model $root, int $revision, VersionSet $anchor): Builder
    {
        $anchor_id = (int) $anchor->getKey();
        $from_sequence = $anchor->baseline_from_sequence;

        return $root->versions()
            ->getQuery()
            ->without('versionable')
            ->reorder()
            ->where('version_set_id', '<=', $revision)
            ->where(static fn (Builder $query): Builder => $query
                ->where('version_set_id', '>', $anchor_id)
                ->orWhere(static fn (Builder $in_anchor): Builder => $in_anchor
                    ->where('version_set_id', $anchor_id)
                    ->when($from_sequence !== null, static fn (Builder $image): Builder => $image->where('sequence', '>=', $from_sequence))))
            ->orderBy('version_set_id')
            ->orderBy('sequence');
    }
}
