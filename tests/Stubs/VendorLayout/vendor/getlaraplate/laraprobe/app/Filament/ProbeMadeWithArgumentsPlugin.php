<?php

declare(strict_types=1);

namespace Laraplate\Probe\Filament;

use Filament\Contracts\Plugin;
use Filament\Panel;

/**
 * A panel plugin of the fixture whose static `make()` needs an argument, so discovery cannot build it.
 */
final class ProbeMadeWithArgumentsPlugin implements Plugin
{
    public function __construct(private readonly string $id) {}

    public static function make(string $id): self
    {
        return new self($id);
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
