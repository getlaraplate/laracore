<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Overrides\Command;
use Laraplate\Core\Versioning\AggregateAnchors;
use Laraplate\Core\Versioning\CompactionPlanner;
use Laraplate\Core\Versioning\Exceptions\CompactionRefusedException;
use Laraplate\Core\Versioning\HistoryCompactor;
use Laraplate\Core\Versioning\HistoryRoots;
use Override;

/**
 * Shortens the history of live records at a cut-off revision chosen per record (D18, D64): by age (`--older-than`, the
 * record's latest revision older than that many days) or by count (`--keep`, the revision that leaves that many newer
 * ones after it). A merged diff by default, a snapshot rewrite with `--snapshot`; `--dry-run` reports and writes
 * nothing. A record the compaction refuses is reported with its reason and the others go on; a record deleted for good
 * is never touched. Manual: nothing schedules it.
 */
final class CompactVersions extends Command
{
    #[Override]
    protected $signature = 'versions:compact
        {--older-than= : Compact each record at its latest revision older than this many days}
        {--keep= : Compact each record at the revision that leaves this many newer ones after it}
        {--model= : Only the records of this model class or morph alias}
        {--id= : Only the record with this key (needs --model)}
        {--snapshot : Rewrite the cut-off revision as a snapshot and forget the original values before it}
        {--dry-run : Report what would be compacted and write nothing}';

    #[Override]
    protected $description = 'Compact the version history of live records at a cut-off revision <fg=green>(⚡ Laraplate\Core)</fg=green>';

    /**
     * @var array{compacted: int, refused: int, unchanged: int}
     */
    private array $counts = ['compacted' => 0, 'refused' => 0, 'unchanged' => 0];

    public function handle(HistoryCompactor $compactor, CompactionPlanner $planner, AggregateAnchors $anchors, HistoryRoots $roots): int
    {
        // Present is what counts: `--older-than` given with no value is a mistake to report, not an option left out.
        $by_age = $this->input->hasParameterOption('--older-than');
        $by_count = $this->input->hasParameterOption('--keep');
        $older_than = $by_age ? (string) $this->option('older-than') : null;
        $keep = $by_count ? (string) $this->option('keep') : null;

        if ($by_age === $by_count) {
            $this->error('Give exactly one of --older-than=<days> and --keep=<count>. No version was written.');

            return self::FAILURE;
        }

        $limit = $older_than ?? $keep;

        if (! is_string($limit) || ! ctype_digit($limit)) {
            $this->error('The limit must be a whole number of days or revisions. No version was written.');

            return self::FAILURE;
        }

        $class = $this->modelClass();

        if ($class === false) {
            return self::FAILURE;
        }

        $id = $this->option('id');

        if ($id !== null && $class === null) {
            $this->error('--id needs --model. No version was written.');

            return self::FAILURE;
        }

        $roots->eachLiveRecord($class, is_string($id) ? $id : null, function (Model $record) use ($compactor, $planner, $anchors, $older_than, $limit): void {
            $this->compactRecord($record, $compactor, $planner, $anchors, $older_than !== null, (int) $limit);
        });

        $this->info(sprintf(
            '%s: %d, refused: %d, left as they were: %d.',
            $this->option('dry-run') ? 'Would compact' : 'Compacted',
            $this->counts['compacted'],
            $this->counts['refused'],
            $this->counts['unchanged'],
        ));

        return self::SUCCESS;
    }

    /**
     * @param  Model&HasVersions  $record
     */
    private function compactRecord(Model $record, HistoryCompactor $compactor, CompactionPlanner $planner, AggregateAnchors $anchors, bool $byAge, int $limit): void
    {
        $sets = $anchors->setsOf($record)->orderByDesc('id');
        $cutoff = $byAge
            ? $sets->where('created_at', '<', now()->subDays($limit))->value('id')
            : $sets->skip($limit)->value('id');
        $name = sprintf('%s #%s', $record::class, (string) $record->getKey());

        if (! is_numeric($cutoff)) {
            $this->counts['unchanged']++;

            return;
        }

        try {
            if ($this->option('dry-run')) {
                $plan = $planner->plan($record, (int) $cutoff);
                $changes = $plan->isEmpty() ? null : sprintf('%d set(s) before the anchor, %d in the stretch', count($plan->setsBeforeAnchor), count($plan->stretch));
            } else {
                $report = $compactor->compact($record, (int) $cutoff, (bool) $this->option('snapshot'));
                $changes = $report->changedNothing() ? null : sprintf('%d set(s) and %d row(s) removed, %d row(s) rewritten', $report->setsRemoved, $report->rowsRemoved, $report->rowsRewritten);
            }
        } catch (CompactionRefusedException $exception) {
            $this->counts['refused']++;
            $this->warn(sprintf('%s refused at revision %d: [%s] %s', $name, (int) $cutoff, $exception->reason, $exception->getMessage()));

            return;
        }

        if ($changes === null) {
            $this->counts['unchanged']++;

            return;
        }

        $this->counts['compacted']++;
        $this->line(sprintf('%s at revision %d: %s.', $name, (int) $cutoff, $changes));
    }

    /**
     * The model class `--model` names, null without it, false when it names no versioned model.
     *
     * @return class-string<Model>|false|null
     */
    private function modelClass(): string|false|null
    {
        $model = $this->option('model');

        if (! is_string($model)) {
            return null;
        }

        $class = HistoryRoots::versionedClass($model);

        if ($class === null) {
            $this->error(sprintf("'%s' is not a versioned model class or morph alias. No version was written.", $model));

            return false;
        }

        return $class;
    }
}
