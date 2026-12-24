<?php

declare(strict_types=1);

namespace Laraplate\Core\Services;

use Laraplate\Core\Contracts\OutboxPublisher;
use Laraplate\Core\Models\OutboxEvent;

final readonly class StubOutboxPublisher implements OutboxPublisher
{
    public function publish(OutboxEvent $event): void
    {
        // Applications bind a transport-specific publisher when external delivery is required.
    }
}
