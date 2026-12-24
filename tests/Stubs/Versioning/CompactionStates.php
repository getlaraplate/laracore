<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Versioning\AggregateAnchors;
use RuntimeException;

/**
 * The state of a record rebuilt from its history at a revision, the way a revert reads it: the root's columns, its
 * translations and its links. A compaction must leave it identical at the cut-off and after it.
 */
final class CompactionStates
{
    /**
     * @return array{columns: array<string, mixed>, translations: array<string, array<string, mixed>>, links: array<string, array<int|string, array<string, mixed>>>}
     */
    public static function at(Model $root, int $revision): array
    {
        $anchors = app(AggregateAnchors::class);
        $anchor = $anchors->anchorAtOrBefore($root, $revision);

        if (! $anchor instanceof VersionSet) {
            throw new RuntimeException('No complete anchor at or before revision ' . $revision . '.');
        }

        $row = $root->versions()
            ->without('versionable')
            ->reorder()
            ->whereNull('relation_path')
            ->where('version_set_id', '<=', $revision)
            ->orderByDesc('version_set_id')
            ->orderByDesc('sequence')
            ->first();

        if (! $row instanceof Version) {
            throw new RuntimeException('No row of the record at or before revision ' . $revision . '.');
        }

        return [
            'columns' => $row->stateAsOf(),
            'translations' => method_exists($root, 'translations') ? $anchors->translationsAsOf($root, $revision, $anchor) : [],
            'links' => $anchors->linksAsOf($root, $revision, $anchor),
        ];
    }

    /**
     * @param  list<int>  $revisions
     * @return array<int, array{columns: array<string, mixed>, translations: array<string, array<string, mixed>>, links: array<string, array<int|string, array<string, mixed>>>}>
     */
    public static function atEach(Model $root, array $revisions): array
    {
        $states = [];

        foreach ($revisions as $revision) {
            $states[$revision] = self::at($root, $revision);
        }

        return $states;
    }
}
