<?php

declare(strict_types=1);

namespace Laraplate\Core\Listeners;

use Illuminate\Queue\Events\JobProcessing;
use Laraplate\Core\Services\DatabaseConfigOverlay;
use Laraplate\Core\Services\PerModelSettingResolver;

/**
 * Re-applies database settings to config before every queued job.
 *
 * A worker boots once, so the boot-time overlay in CoreServiceProvider alone would freeze
 * database-backed config for the worker's lifetime. The worker drops scoped instances before
 * each job, so the resolver injected here is new and reads the persistent cache that the
 * process saving a setting invalidates.
 */
final readonly class ApplySettingsOverlayBeforeJob
{
    public function __construct(
        private DatabaseConfigOverlay $overlay,
        private PerModelSettingResolver $settings,
    ) {}

    public function handle(JobProcessing $event): void
    {
        // A sync job runs inside the request that dispatched it, whose middleware already
        // applied the overlay: re-applying would only overwrite config set during that request.
        if ($event->connectionName === 'sync') {
            return;
        }

        $this->overlay->applyFromDatabase($this->settings);
    }
}
