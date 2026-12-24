<?php

declare(strict_types=1);

namespace Laraplate\Core\Listeners;

use Illuminate\Queue\Events\JobProcessing;
use Laraplate\Core\Authorization\PermissionDecisionMemo;
use Laraplate\Core\Authorization\PermissionExistenceMemo;

/**
 * Drops the remembered permission existence and select decisions before every queued job, so a worker never trusts
 * an authorization answer older than the job it is about to run.
 */
final readonly class FlushAuthorizationMemosBeforeJob
{
    public function handle(JobProcessing $event): void
    {
        // A sync job runs inside the request that dispatched it, which just computed the answers.
        if ($event->connectionName === 'sync') {
            return;
        }

        PermissionExistenceMemo::flush();
        PermissionDecisionMemo::flush();
    }
}
