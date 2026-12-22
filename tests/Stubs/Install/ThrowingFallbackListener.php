<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Laraplate\Core\Events\ModuleActivatorFellBack;
use RuntimeException;

/**
 * A listener of the activator fallback that fails, as one queued on the backend that just failed would.
 */
final class ThrowingFallbackListener
{
    public function handle(ModuleActivatorFellBack $event): void
    {
        throw new RuntimeException('Queue connection refused for secret-listener-detail');
    }
}
