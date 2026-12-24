<?php

declare(strict_types=1);

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Redis\RedisServiceProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Translation\TranslationServiceProvider;
use Laraplate\Core\Install\LaraplateBootstrapServiceProvider;
use Laraplate\Core\Tests\Stubs\Install\InertModulesServiceProvider;

it('is the only provider Core declares for discovery', function (): void {
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['extra']['laravel']['providers'])->toBe([LaraplateBootstrapServiceProvider::class]);
});

it('registers the install and queues commands', function (): void {
    $commands = Artisan::all();

    expect($commands)->toHaveKeys(['laraplate:install', 'laraplate:queues']);
    expect($commands['laraplate:install']->getDefinition()->getOptions())
        ->toHaveKeys(['modules', 'pretend', 'migrate', 'patch-user', 'continue']);
});

it('prints the setup notice when Core is not loaded', function (): void {
    $stream = fopen('php://memory', 'w+');
    $fresh = new Application(base_path());
    $fresh->instance('config', new Repository([]));
    $fresh->instance(LaraplateBootstrapServiceProvider::NOTICE_STREAM_BINDING, $stream);

    expect($fresh->runningInConsole())->toBeTrue();

    $fresh->register(LaraplateBootstrapServiceProvider::class)->boot();

    rewind($stream);
    expect(stream_get_contents($stream))->toBe(LaraplateBootstrapServiceProvider::NOTICE . PHP_EOL);
});

it('stays quiet when Core is loaded', function (): void {
    $stream = fopen('php://memory', 'w+');
    app()->instance(LaraplateBootstrapServiceProvider::NOTICE_STREAM_BINDING, $stream);

    (new LaraplateBootstrapServiceProvider(app()))->boot();

    rewind($stream);
    expect(stream_get_contents($stream))->toBe('');
});

it('prints the supervised queues once each', function (): void {
    config()->set('horizon.defaults', [
        'a' => ['queue' => ['default', 'outbox']],
        'b' => ['queue' => ['outbox', 'media-library']],
        'c' => ['queue' => 'imports'],
    ]);

    $this->artisan('laraplate:queues')->expectsOutput('default,outbox,media-library,imports')->assertSuccessful();
});

it('registers the early providers once', function (): void {
    $first = app()->register(LaraplateBootstrapServiceProvider::class);
    $before = count(app()->getLoadedProviders());

    expect(app()->register(LaraplateBootstrapServiceProvider::class))->toBe($first)
        ->and(count(app()->getLoadedProviders()))->toBe($before);
});

it('registers Redis, the cache, the filesystem and the translator before itself, in that order', function (): void {
    $fresh = new Application(base_path());
    $fresh->instance('config', new Repository([]));
    $fresh->instance(LaraplateBootstrapServiceProvider::NOTICE_STREAM_BINDING, fopen('php://memory', 'w+'));
    // No database driver extension: only the early framework providers are registered.
    $fresh->instance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static fn (string $extension): bool => false);

    $fresh->register(LaraplateBootstrapServiceProvider::class);

    // The application's base providers come first. Each early provider is registered by the bootstrap provider's
    // register(), which the application marks loaded once it returns: the four, then the bootstrap provider.
    expect(array_slice(array_keys($fresh->getLoadedProviders()), -5))->toBe([
        RedisServiceProvider::class,
        CacheServiceProvider::class,
        FilesystemServiceProvider::class,
        TranslationServiceProvider::class,
        LaraplateBootstrapServiceProvider::class,
    ]);
});

it('says in the console when the module repository registered before the early providers', function (array $before, string $notice): void {
    $stream = fopen('php://memory', 'w+');
    $fresh = new Application(base_path());
    $fresh->instance('config', new Repository([]));
    $fresh->instance(LaraplateBootstrapServiceProvider::NOTICE_STREAM_BINDING, $stream);
    $fresh->instance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static fn (string $extension): bool => false);

    foreach ($before as $provider) {
        $fresh->register($provider);
    }

    $fresh->register(LaraplateBootstrapServiceProvider::class);

    rewind($stream);
    expect(stream_get_contents($stream))->toBe($notice);
})->with([
    'the module repository first' => [[InertModulesServiceProvider::class], LaraplateBootstrapServiceProvider::LATE_NOTICE . PHP_EOL],
    'the cache before it, Redis after it' => [[CacheServiceProvider::class, InertModulesServiceProvider::class, RedisServiceProvider::class], LaraplateBootstrapServiceProvider::LATE_NOTICE . PHP_EOL],
    'Redis and the cache before it, as the host hook does' => [[RedisServiceProvider::class, CacheServiceProvider::class, InertModulesServiceProvider::class], ''],
    'no module repository yet, as package discovery orders it' => [[], ''],
]);
