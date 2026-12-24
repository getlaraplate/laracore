<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Laraplate\Core\Models\Setting;

final class HasRecordsResourceHarness
{
    public static function getModel(): string
    {
        return Setting::class;
    }
}
