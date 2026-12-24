<?php

declare(strict_types=1);

namespace Laraplate\Probe\Filament;

use Coolsam\Modules\Concerns\ModuleFilamentPlugin;
use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * The panel plugin of the vendor-layout fixture module.
 */
final class ProbePlugin implements Plugin
{
    use ModuleFilamentPlugin;

    public function getModuleName(): string
    {
        return 'Probe';
    }

    public function getId(): string
    {
        return 'probe';
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
