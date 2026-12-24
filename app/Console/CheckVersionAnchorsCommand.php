<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Enums\VersionCaptureQuality;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Overrides\Command;
use Laraplate\Core\Versioning\AggregateAnchors;
use Laraplate\Core\Versioning\HistoryRoots;
use Override;

/**
 * Lists the live records whose history does not start from a complete anchor (D18, D47): the earliest set left is not
 * a baseline, was not captured atomically, or holds no image of the record's columns. A history like that cannot be rebuilt from its start, and a
 * compaction has no anchor for it. Records deleted for good are left out: their snapshot is their history (D35).
 */
final class CheckVersionAnchorsCommand extends Command
{
    #[Override]
    protected $signature = 'versions:check-anchors {--model= : Only the records of this model class or morph alias}';

    #[Override]
    protected $description = 'List the records whose history does not start from a complete image <fg=green>(⚡ Laraplate\Core)</fg=green>';

    public function handle(HistoryRoots $roots, AggregateAnchors $anchors): int
    {
        $model = $this->option('model');
        $class = is_string($model) ? HistoryRoots::versionedClass($model) : null;

        if (is_string($model) && $class === null) {
            $this->error(sprintf("'%s' is not a versioned model class or morph alias.", $model));

            return self::FAILURE;
        }

        $listed = 0;

        $roots->eachLiveRecord($class, null, function (Model $record) use ($anchors, &$listed): void {
            $reason = $this->missingAnchor($record, $anchors);

            if ($reason !== null) {
                $listed++;
                $this->line(sprintf('%s #%s: %s', $record::class, (string) $record->getKey(), $reason));
            }
        });

        if ($listed > 0) {
            $this->error(sprintf('%d record(s) whose history does not start from a complete image.', $listed));

            return self::FAILURE;
        }

        $this->info('Every history starts from a complete image.');

        return self::SUCCESS;
    }

    /**
     * Why the record's earliest set is no complete image, null when it is one.
     *
     * @param  Model&HasVersions  $record
     */
    private function missingAnchor(Model $record, AggregateAnchors $anchors): ?string
    {
        $earliest = $anchors->setsOf($record)->orderBy('id')->first();

        if (! $earliest instanceof VersionSet) {
            return null;
        }

        if ($earliest->kind !== VersionSetKind::Baseline) {
            return sprintf('the earliest revision, %d, is not a baseline', (int) $earliest->getKey());
        }

        // A baseline captured less than atomically may miss a change committed beside it: no compaction starts from it
        // (D47). A plain model created outside an application transaction has one.
        if ($earliest->capture !== VersionCaptureQuality::Atomic) {
            return sprintf('the earliest revision, %d, was not captured atomically', (int) $earliest->getKey());
        }

        $has_image = $record->versions()
            ->reorder()
            ->where('version_set_id', $earliest->getKey())
            ->whereNull('relation_path')
            ->where('version_strategy', VersionStrategy::SNAPSHOT)
            ->where('change_type', '!=', VersionChangeType::Deleted)
            ->when($earliest->baseline_from_sequence !== null, static fn (Builder $query): Builder => $query->where('sequence', '>=', $earliest->baseline_from_sequence))
            ->exists();

        return $has_image ? null : sprintf('the earliest revision, %d, holds no image of the record', (int) $earliest->getKey());
    }
}
