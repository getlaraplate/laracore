<?php

declare(strict_types=1);

namespace Laraplate\Core\Listeners;

use Laraplate\Core\Events\ModelRequiresIndexing;
use Laraplate\Core\Search\Jobs\IndexInSearchJob;

final class IndexModelFallbackListener
{
    public function handle(ModelRequiresIndexing $event): void
    {
        // If AI has already handled, do nothing
        if ($event->isHandled()) {
            return;
        }

        // AI didn't handle (disabled or module not configured)
        // Dispatch only indexing without embeddings
        if ($event->sync) {
            new IndexInSearchJob($event->model)->handle();
        } else {
            dispatch(new IndexInSearchJob($event->model));
        }
    }
}
