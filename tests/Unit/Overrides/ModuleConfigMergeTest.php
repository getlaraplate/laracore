<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Support\ServiceProvider;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;
use Laraplate\Core\Tests\Stubs\Overrides\ProbeConfigServiceProvider;

beforeEach(function (): void {
    $this->previousModulesConfig = config('modules');
    config()->set('modules.paths.generator.config.path', 'config');

    $this->tree = new FakeModuleTree(Container::getInstance())
        ->module('Probe', 'laraprobe', 'Laraplate\\Probe')
        ->install();
    $this->applicationConfig = $this->tree->base . '/application/config';
    mkdir($this->applicationConfig, 0o777, true);

    // The publish lists are static: a group keeps what an earlier test registered.
    unset(ServiceProvider::$publishes[ProbeConfigServiceProvider::class], ServiceProvider::$publishGroups['probe-config']);

    $this->provider = new ProbeConfigServiceProvider(Container::getInstance(), $this->applicationConfig);
});

afterEach(function (): void {
    $this->tree->cleanUp();
    config()->set('modules', $this->previousModulesConfig);
    config()->set('probe', null);
    config()->set('services', null);
});

/**
 * Writes a configuration file of the application and loads it, as the framework does before any provider registers.
 *
 * @param  array<array-key, mixed>  $values
 */
function config_merge_application_file(string $directory, string $key, array $values): void
{
    file_put_contents($directory . '/' . $key . '.php', '<?php return ' . var_export($values, true) . ';');
    config()->set($key, $values);
}

/**
 * Writes a configuration file of the module Probe.
 *
 * @param  array<array-key, mixed>  $values
 */
function config_merge_module_file(FakeModuleTree $tree, string $file, array $values): void
{
    $tree->file('Probe', 'config/' . $file, '<?php return ' . var_export($values, true) . ';');
}

it('lets the application value win', function (): void {
    config_merge_application_file($this->applicationConfig, 'probe', ['driver' => 'application', 'nested' => ['child' => 'application']]);
    config_merge_module_file($this->tree, 'probe.php', ['driver' => 'module', 'nested' => ['child' => 'module']]);

    $this->provider->publicRegisterConfig();

    expect(config('probe.driver'))->toBe('application')
        ->and(config('probe.nested.child'))->toBe('application');
});

it('fills keys the application lacks', function (): void {
    config_merge_application_file($this->applicationConfig, 'probe', ['driver' => 'application']);
    config_merge_module_file($this->tree, 'probe.php', ['driver' => 'module', 'queue' => 'module']);
    config_merge_module_file($this->tree, 'services.php', ['geocoding' => ['provider' => 'nominatim']]);

    $this->provider->publicRegisterConfig();

    expect(config('probe'))->toBe(['driver' => 'application', 'queue' => 'module'])
        ->and(config('services.geocoding.provider'))->toBe('nominatim');
});

it('fills nested keys of an associative array', function (): void {
    config_merge_application_file($this->applicationConfig, 'probe', ['stores' => ['redis' => ['connection' => 'application']]]);
    config_merge_module_file($this->tree, 'probe.php', [
        'stores' => [
            'redis' => ['connection' => 'module', 'lock_connection' => 'module'],
            'sessions' => ['driver' => 'redis'],
        ],
    ]);

    $this->provider->publicRegisterConfig();

    expect(config('probe.stores'))->toBe([
        'redis' => ['connection' => 'application', 'lock_connection' => 'module'],
        'sessions' => ['driver' => 'redis'],
    ]);
});

it('takes a list whole from the application', function (): void {
    config_merge_application_file($this->applicationConfig, 'probe', ['features' => ['registration'], 'empty' => []]);
    config_merge_module_file($this->tree, 'probe.php', [
        'features' => ['reset-passwords', 'update-passwords'],
        'empty' => ['module'],
        'paths' => ['first', 'second'],
    ]);

    $this->provider->publicRegisterConfig();

    expect(config('probe.features'))->toBe(['registration'])
        ->and(config('probe.empty'))->toBe([])
        ->and(config('probe.paths'))->toBe(['first', 'second']);
});

it('lets a module value win over a package default the application does not set', function (): void {
    // A package provider registered before the modules: its defaults are in the repository, not in an application file.
    config()->set('probe', ['features' => ['registration', 'reset-passwords', 'two-factor-authentication'], 'views' => true, 'guard' => 'web']);
    config_merge_module_file($this->tree, 'probe.php', ['features' => ['reset-passwords'], 'views' => false]);

    $this->provider->publicRegisterConfig();

    expect(config('probe'))->toBe(['features' => ['reset-passwords'], 'views' => false, 'guard' => 'web']);
});

it('keeps the keys the configuration already has first and adds the module keys after them', function (string $source): void {
    // lab404/laravel-impersonate takes the first guard of the list that has a user: `web` stays first.
    $guards = ['guards' => ['web' => ['driver' => 'session'], 'sanctum' => ['driver' => 'sanctum']]];

    if ($source === 'application file') {
        config_merge_application_file($this->applicationConfig, 'probe', $guards);
    } else {
        config()->set('probe', $guards);
    }

    config_merge_module_file($this->tree, 'probe.php', ['guards' => ['admin' => ['driver' => 'session'], 'api' => ['driver' => 'sanctum'], 'sanctum' => ['driver' => 'module']]]);

    $this->provider->publicRegisterConfig();

    expect(array_keys(config('probe.guards')))->toBe(['web', 'sanctum', 'admin', 'api']);
})->with(['application file', 'framework default']);

it('registers config without a generator path', function (): void {
    $modules = config('modules');
    unset($modules['paths']['generator']['config']['path']);
    config()->set('modules', $modules);
    config_merge_module_file($this->tree, 'config.php', ['enabled' => true]);

    $this->provider->publicRegisterConfig();

    expect(config('probe.enabled'))->toBeTrue();
});

it('publishes each module config under its own tag', function (): void {
    config_merge_module_file($this->tree, 'config.php', ['enabled' => true]);
    config_merge_module_file($this->tree, 'services.php', ['geocoding' => []]);
    $module_config = $this->tree->pathOf('Probe') . '/config';

    $this->provider->publicRegisterConfig();

    $published = ServiceProvider::pathsToPublish(ProbeConfigServiceProvider::class, 'probe-config');
    ksort($published);

    expect($published)->toBe([
        $module_config . '/config.php' => $this->applicationConfig . '/probe.php',
        $module_config . '/services.php' => $this->applicationConfig . '/services.php',
    ])
        ->and(ServiceProvider::$publishGroups)->not->toHaveKey($module_config);
});
