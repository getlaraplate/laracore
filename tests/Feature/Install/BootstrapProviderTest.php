<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Laraplate\Core\Install\LaraplateBootstrapServiceProvider;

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
