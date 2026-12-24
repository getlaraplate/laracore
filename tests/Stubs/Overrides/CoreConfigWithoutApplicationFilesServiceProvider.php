<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Overrides;

use Laraplate\Core\Overrides\ServiceProvider;
use Override;

/**
 * Core's configuration merge for an application that has no file of its own in `config/`: the application's
 * configuration directory points at a folder that does not exist, so only Core's file and the repository count.
 */
final class CoreConfigWithoutApplicationFilesServiceProvider extends ServiceProvider
{
    #[Override]
    protected string $name = 'Core';

    #[Override]
    protected string $nameLower = 'core';

    /**
     * Merges Core's `config/<key>.php` under `<key>`, as an application whose configuration is not cached.
     */
    public function mergeCoreFile(string $key): void
    {
        $this->app->instance('config_loaded_from_cache', false);

        $this->mergeConfigFrom(module_path('Core', 'config/' . $key . '.php'), $key);
    }

    #[Override]
    protected function applicationConfigPath(string $file): string
    {
        return storage_path('framework/missing-application-config/' . $file);
    }
}
