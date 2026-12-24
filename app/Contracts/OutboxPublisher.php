<?php

declare(strict_types=1);

namespace Laraplate\Core\Contracts;

use Laraplate\Core\Models\OutboxEvent;

interface OutboxPublisher
{
    public function publish(OutboxEvent $event): void;
}
