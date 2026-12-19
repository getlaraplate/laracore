<?php

declare(strict_types=1);

namespace Laraplate\Core\Listeners;

use Illuminate\Queue\Events\JobProcessing;
use Laraplate\Core\Search\Support\IndexExistenceMemo;

/**
 * Drops the remembered index existence before every queued job, so a worker never trusts an
 * answer older than the job it is about to run (an index may have been deleted meanwhile).
 */
final readonly class FlushIndexExistenceBeforeJob
{
    public function handle(JobProcessing $event): void
    {
        // A sync job runs inside the request that dispatched it, which just checked the index.
        if ($event->connectionName === 'sync') {
            return;
        }

        IndexExistenceMemo::flush();
    }
}
