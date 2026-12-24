<?php

declare(strict_types=1);

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Redis\RedisServiceProvider;
use Illuminate\Translation\TranslationServiceProvider;
use Nwidart\Modules\LaravelModulesServiceProvider;

/**
 * The module repository resolves the activator while it registers, and the database activator reads the module
 * statuses through the cache. The framework adds its deferred services only after every eager provider has
 * registered, so these four providers must be registered before the module repository, not resolved on demand.
 */
it('registers the early framework providers before the module repository', function (): void {
    $loaded = array_keys(app()->getLoadedProviders());
    $modules_position = array_search(LaravelModulesServiceProvider::class, $loaded, true);

    expect($modules_position)->toBeInt();

    foreach ([
        RedisServiceProvider::class,
        CacheServiceProvider::class,
        FilesystemServiceProvider::class,
        TranslationServiceProvider::class,
    ] as $provider) {
        $position = array_search($provider, $loaded, true);

        expect($position)->toBeInt()
            ->and($position)->toBeLessThan($modules_position, "{$provider} is registered after the module repository");
    }
});
