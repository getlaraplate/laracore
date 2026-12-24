<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Illuminate\Contracts\Queue\ShouldQueue;
use Laraplate\Core\Versioning\Contracts\VersionSetManagerInterface;

final class ObserveVersionSetStateJob implements ShouldQueue
{
    public static ?bool $sawActiveSet = null;

    public function handle(VersionSetManagerInterface $manager): void
    {
        self::$sawActiveSet = $manager->current() !== null;
    }
}
