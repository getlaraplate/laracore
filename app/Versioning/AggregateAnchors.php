<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Enums\VersionCaptureQuality;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Versioning\Data\VersionSetRoot;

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
     * Where the last compaction of the record cut (D46, D64): the highest set holding a row marked `compacted_at`, null
     * for a record never compacted. No revision before it can be reverted to.
     *
     * @param  Model&HasVersions  $root
     */
    public function compactedBefore(Model $root): ?int
    {
        $cutoff = $root->versions()->reorder()->whereNotNull('compacted_at')->max('version_set_id');

        return is_numeric($cutoff) ? (int) $cutoff : null;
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
     * The record's translations as of the revision, locale to fields, replayed from the anchor: a locale whose last
     * row up to the revision is `deleted` is absent.
     *
     * @param  Model&HasVersions  $root
     * @return array<string, array<string, mixed>>
     */
    public function translationsAsOf(Model $root, int $revision, VersionSet $anchor): array
    {
        $locales = [];

        foreach ($this->rowsFromAnchor($root, 'translations', $revision, $anchor) as $row) {
            $locale = is_array($row->subject_key) ? ($row->subject_key['locale'] ?? null) : null;

            if (is_string($locale)) {
                $locales[$locale] = self::replay($locales[$locale] ?? null, $row);
            }
        }

        $locales = array_filter($locales, static fn (?array $fields): bool => $fields !== null);
        // By locale, not by the revision that first named it: a compaction moves where a stream first appears.
        ksort($locales);

        return $locales;
    }

    /**
     * The membership of every relation the record registers as of the revision, replayed from the anchor: relation,
     * then linked key, then the pivot columns the relation declares (D41). A link whose last row up to the revision
     * is `deleted` is absent.
     *
     * @param  Model&HasVersions  $root
     * @return array<string, array<int|string, array<string, mixed>>>
     */
    public function linksAsOf(Model $root, int $revision, VersionSet $anchor): array
    {
        $descriptors = method_exists($root, 'versionedRelationDescriptors') ? $root->versionedRelationDescriptors() : [];
        $links = [];

        foreach ($descriptors as $descriptor) {
            $members = [];

            foreach ($this->rowsFromAnchor($root, $descriptor->relation, $revision, $anchor) as $row) {
                $id = is_array($row->subject_key) ? ($row->subject_key['id'] ?? null) : null;

                if (is_int($id) || is_string($id)) {
                    $members[$id] = self::replay($members[$id] ?? null, $row);
                }
            }

            $members = array_filter($members, static fn (?array $pivot): bool => $pivot !== null);
            ksort($members);
            $links[$descriptor->relation] = $members;
        }

        return $links;
    }

    /**
     * The state of one subject of a stream after a row, given the state before it: none after a `deleted` row, the
     * row's contents after a creation or a `SNAPSHOT` row, which are complete images (D45 rule 3), the contents
     * merged over the state otherwise.
     *
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>|null
     */
    public static function replay(?array $state, Version $row): ?array
    {
        $contents = is_array($row->contents) ? $row->contents : [];

        return match (true) {
            $row->change_type === VersionChangeType::Deleted => null,
            $row->change_type === VersionChangeType::Created, $row->getStoredVersionStrategy() === VersionStrategy::SNAPSHOT => $contents,
            default => array_merge($state ?? [], $contents),
        };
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
