<?php

declare(strict_types=1);

namespace Laraplate\Core\Seeding;

use Laraplate\Core\Models\SeedRun;

/**
 * Records the progress of a seeder orchestration run, one row per node, so a
 * failed run can be resumed instead of repeated from scratch.
 */
final class SeedLedger
{
    public function start(string $runId, string $node): void
    {
        SeedRun::query()->updateOrCreate(
            ['run_id' => $runId, 'node' => $node],
            ['status' => 'running', 'started_at' => now(), 'finished_at' => null, 'error' => null],
        );
    }

    public function succeed(string $runId, string $node, string $contentHash): void
    {
        SeedRun::query()
            ->where('run_id', $runId)
            ->where('node', $node)
            ->update([
                'status' => 'succeeded',
                'content_hash' => $contentHash,
                'finished_at' => now(),
            ]);
    }

    public function fail(string $runId, string $node, string $error): void
    {
        SeedRun::query()
            ->where('run_id', $runId)
            ->where('node', $node)
            ->update(['status' => 'failed', 'error' => $error, 'finished_at' => now()]);
    }

    /**
     * @return list<string>
     */
    public function completedNodes(string $runId): array
    {
        return SeedRun::query()
            ->where('run_id', $runId)
            ->where('status', 'succeeded')
            ->orderBy('id')
            ->pluck('node')
            ->all();
    }

    /**
     * Resolve the run to resume, if any.
     *
     * Must resolve against the newest run overall, not the newest *failed*
     * run: a failure that was never resumed would otherwise stay the answer
     * forever, even after later runs succeeded — a deploy script that
     * habitually passes --resume would then skip every node that already
     * succeeded in one of those later runs while exiting 0, silently not
     * applying the alignment it was invoked to apply.
     */
    public function lastFailedRunId(): ?string
    {
        $latest = SeedRun::query()->latest('id')->first(['run_id', 'status']);

        if ($latest === null || $latest->getAttribute('status') !== 'failed') {
            return null;
        }

        return $latest->getAttribute('run_id');
    }
}
