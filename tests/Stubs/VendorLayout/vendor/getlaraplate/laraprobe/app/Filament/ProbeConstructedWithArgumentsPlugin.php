<?php

declare(strict_types=1);

namespace Laraplate\Probe\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * A panel plugin of the fixture without `make()` whose constructor needs an argument, so discovery cannot build it.
 */
final readonly class ProbeConstructedWithArgumentsPlugin implements Plugin
{
    public function __construct(private string $id) {}

    public function getId(): string
    {
        return $this->id;
    }

    public function register(Panel $panel): void
    {
        //
    }

    public function boot(Panel $panel): void
    {
        //
    }
}
