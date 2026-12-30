<?php

declare(strict_types=1);

use Laraplate\Core\Install\ModuleCatalog;
use Laraplate\Core\Install\ModuleRepositories;

it('points a package at the GitHub repository of the same name', function (): void {
    expect((new ModuleRepositories(new ModuleCatalog()))->url('getlaraplate/larames'))->toBe('https://github.com/getlaraplate/larames');
});

it('writes one composer config line per package, in the order given', function (): void {
    expect((new ModuleRepositories(new ModuleCatalog()))->configCommands(['getlaraplate/larames', 'getlaraplate/laraerp']))->toBe([
        'composer config repositories.larames \'{"type":"vcs","url":"https://github.com/getlaraplate/larames","no-api":true}\'',
        'composer config repositories.laraerp \'{"type":"vcs","url":"https://github.com/getlaraplate/laraerp","no-api":true}\'',
    ]);
});

it('names the repository of Core too', function (): void {
    expect((new ModuleRepositories(new ModuleCatalog()))->configCommands(['getlaraplate/laracore']))->toBe([
        'composer config repositories.laracore \'{"type":"vcs","url":"https://github.com/getlaraplate/laracore","no-api":true}\'',
    ]);
});

it('refuses a package outside the catalog', function (string $package): void {
    $repositories = new ModuleRepositories(new ModuleCatalog());

    expect(fn (): array => $repositories->configCommands([$package]))->toThrow(InvalidArgumentException::class)
        ->and(fn (): string => $repositories->url($package))->toThrow(InvalidArgumentException::class);
})->with(['another vendor' => 'laravel/prompts', 'an unknown module' => 'getlaraplate/larazzz']);
