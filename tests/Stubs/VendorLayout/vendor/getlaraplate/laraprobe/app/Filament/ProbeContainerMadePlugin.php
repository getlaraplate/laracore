<?php

declare(strict_types=1);

namespace Laraplate\Probe\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * A panel plugin of the fixture built as coolsam's `ModuleFilamentPlugin` builds one: a `make()` without parameters
 * that asks the container, whose constructor needs a scalar the container cannot give.
 */
final class ProbeContainerMadePlugin implements Plugin
{
    public function __construct(private readonly string $id) {}

    public static function make(): static
    {
        return app(self::class);
    }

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
