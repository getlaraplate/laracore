<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Nwidart\Modules\LaravelModulesServiceProvider;
use Override;

/**
 * Stands for nwidart/laravel-modules in a provider order, without building the module repository.
 */
final class InertModulesServiceProvider extends LaravelModulesServiceProvider
{
    #[Override]
    public function register(): void {}

    #[Override]
    public function boot(): void {}
}
