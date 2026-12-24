<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Helpers\ModuleMultiActivator;
use Laraplate\Core\Tests\Stubs\Overrides\CoreConfigWithoutApplicationFilesServiceProvider;
use Nwidart\Modules\Activators\FileActivator;

it('publishes the install templates under laraplate-install-config', function (): void {
    $templates = module_path('Core', 'resources/install/config');

    expect(ServiceProvider::pathsToPublish(null, 'laraplate-install-config'))->toBe([
        $templates . '/modules.php' => config_path('modules.php'),
        $templates . '/filament-modules.php' => config_path('filament-modules.php'),
        $templates . '/horizon.php' => config_path('horizon.php'),
    ]);
});

it('scans vendor getlaraplate and keeps the application modules in the modules template', function (): void {
    $template = require module_path('Core', 'resources/install/config/modules.php');

    expect($template['scan'])->toBe(['enabled' => true, 'paths' => [base_path('vendor/getlaraplate/*')]])
        ->and($template['paths']['modules'])->toBe(base_path('Modules'))
        ->and($template['stubs']['path'])->toBe(base_path('vendor/getlaraplate/laracore/stubs'))
        ->and($template['activator'])->toBe(env('MODULES_ACTIVATOR', 'multi'))
        ->and(array_map(static fn (array $activator): string => $activator['class'], $template['activators']))->toBe([
            'file' => FileActivator::class,
            'database' => ModuleDatabaseActivator::class,
            'multi' => ModuleMultiActivator::class,
        ])
        ->and($template['activators']['file']['statuses-file'])->toBe(base_path('modules_statuses.json'));
});

it('carries the Horizon supervisors and the Filament module settings of the host in the templates', function (): void {
    expect(require module_path('Core', 'resources/install/config/horizon.php'))->toBe(require config_path('horizon.php'))
        ->and(require module_path('Core', 'resources/install/config/filament-modules.php'))->toBe(require config_path('filament-modules.php'));
});

it('publishes each module config under its own tag', function (): void {
    foreach (['Core' => 'core', 'CMS' => 'cms', 'MES' => 'mes'] as $module => $tag) {
        $sources = array_keys(ServiceProvider::pathsToPublish(null, $tag . '-config'));
        $files = glob(module_path($module, 'config/*.php')) ?: [];

        expect($sources)->toEqualCanonicalizing($files);
    }

    $core = ServiceProvider::pathsToPublish(null, 'core-config');

    expect($core[module_path('Core', 'config/config.php')])->toBe(config_path('core.php'))
        ->and($core[module_path('Core', 'config/database.php')])->toBe(config_path('database.php'));
});

it('defines the guards Laraplate signs in with', function (): void {
    expect(config('auth.guards.admin'))->toBe(['driver' => 'session', 'provider' => 'users'])
        ->and(config('auth.guards.api'))->toBe(['driver' => 'sanctum', 'provider' => 'users']);
});

it('ships the panel settings disabled', function (): void {
    expect(require module_path('Core', 'config/laraplate.php'))->toBe(['panel' => [
        'enabled' => false,
        'default' => false,
        'id' => 'admin',
        'path' => 'admin',
        'guard' => 'admin',
        'vite_theme' => null,
    ]]);
});

it('lets the application file win for the panel keys it sets and keeps Core for the rest', function (): void {
    expect(config('laraplate.panel'))->toEqualCanonicalizing([
        'enabled' => true,
        'default' => true,
        'id' => 'admin',
        'path' => 'admin',
        'guard' => 'admin',
        'vite_theme' => 'resources/css/app.css',
    ]);
});

it('adds the Laraplate database and Redis connections to an application that keeps the stock files', function (): void {
    // The stock files of the framework, as a new application has them: the host's own files have every key already.
    foreach (['database', 'cache', 'app'] as $key) {
        config([$key => require base_path('vendor/laravel/framework/config/' . $key . '.php')]);
    }

    expect(config('database.connections'))->not->toHaveKeys(['oracle', 'db2', 'db2_luw'])
        ->and(config('database.redis'))->not->toHaveKeys(['queues', 'sessions'])
        ->and(config('cache'))->not->toHaveKey('duration')
        ->and(config('app'))->not->toHaveKey('default_locale');

    $provider = new CoreConfigWithoutApplicationFilesServiceProvider(app());

    foreach (['database', 'cache', 'app'] as $key) {
        $provider->mergeCoreFile($key);
    }

    expect(config('database.connections'))->toHaveKeys(['sqlite', 'mysql', 'pgsql', 'oracle', 'db2', 'db2_luw'])
        ->and(config('database.redis'))->toHaveKeys(['default', 'cache', 'queues', 'sessions'])
        ->and(config('cache.duration'))->toHaveKeys(['short', 'medium', 'long', 'day', 'forever'])
        ->and(config('app.default_locale'))->not->toBeNull();
});
