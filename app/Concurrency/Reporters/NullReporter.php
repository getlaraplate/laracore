<?php

declare(strict_types=1);

namespace Laraplate\Core\Concurrency\Reporters;

use Laraplate\Core\Concurrency\BatchOutcome;
use Laraplate\Core\Concurrency\BatchSummary;
use Laraplate\Core\Concurrency\Contracts\BatchReporter;

/**
 * Reporter that swallows every event. Default for the runner.
 */
final readonly class NullReporter implements BatchReporter
{
    public function start(int $totalTasks, int $totalUnits): void {}

    public function progress(BatchOutcome $outcome): void {}

    public function failure(BatchOutcome $outcome): void {}

    public function finish(BatchSummary $summary): void {}
}
