<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Core\Cache\CacheManager;
use Modules\Core\Helpers\ModuleDatabaseActivator;
use Modules\Core\Providers\CoreServiceProvider;

/**
 * Runs a callback as a web request would see the application: not running in console.
 */
function runOutsideConsole(Closure $callback): void
{
    $property = new ReflectionProperty(app(), 'isRunningInConsole');
    $previous = $property->getValue(app());
    $property->setValue(app(), false);

    try {
        $callback();
    } finally {
        $property->setValue(app(), $previous);
    }
}

it('enables the module statuses cache by default', function (): void {
    expect(config('modules.cache.enabled'))->toBeTrue();
});

it('reads the module statuses from the cache once it is warm', function (): void {
    config()->set('modules.cache.driver', config('cache.default'));
    ModuleDatabaseActivator::flushStatusesCache();
    new ModuleDatabaseActivator(app());

    $table = new Modules\Core\Models\Module()->getTable();
    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries, $table): void {
        if (str_contains($query->sql, $table)) {
            $queries[] = $query->sql;
        }
    });

    new ModuleDatabaseActivator(app());

    expect($queries)->toBe([]);
});

it('registers no schedule outside the console', function (): void {
    $before = count(resolve(Schedule::class)->events());

    runOutsideConsole(static function (): void {
        new ReflectionMethod(CoreServiceProvider::class, 'registerCommandSchedules')
            ->invoke(new CoreServiceProvider(app()));
    });

    expect(resolve(Schedule::class)->events())->toHaveCount($before);
});

it('caches the command class list of a module in the console only', function (): void {
    $key = CacheManager::key('modules', 'commands', 'Core');
    Cache::forget($key);

    runOutsideConsole(static function (): void {
        new ReflectionMethod(CoreServiceProvider::class, 'registerCommands')
            ->invoke(new CoreServiceProvider(app()));
    });
    expect(Cache::has($key))->toBeFalse();

    new ReflectionMethod(CoreServiceProvider::class, 'registerCommands')
        ->invoke(new CoreServiceProvider(app()));

    expect(Cache::get($key))->toBeArray()->not->toBeEmpty();
});

it('rescans and overwrites a cached command list that names a missing class', function (): void {
    $key = CacheManager::key('modules', 'commands', 'Core');
    Cache::put($key, ['Modules\\Core\\Console\\DeletedCommand'], 3600);

    new ReflectionMethod(CoreServiceProvider::class, 'registerCommands')
        ->invoke(new CoreServiceProvider(app()));

    expect(Cache::get($key))->toBeArray()->not->toContain('Modules\\Core\\Console\\DeletedCommand')->not->toBeEmpty();
});

it('falls back to the filesystem scan when the cache throws', function (): void {
    Cache::shouldReceive('get')->andThrow(new RuntimeException('cache down'));
    Cache::shouldReceive('put')->andThrow(new RuntimeException('cache down'));

    $provider = new CoreServiceProvider(app());
    $classes = new ReflectionMethod($provider, 'cachedCommandClasses')->invoke($provider, static fn (): array => ['A']);

    expect($classes)->toBe(['A']);
});

it('memoizes the available translations for the process', function (): void {
    $directory = base_path('lang/zz-boot-cost');
    File::deleteDirectory($directory);

    $first = translations();
    File::ensureDirectoryExists($directory);

    try {
        expect(translations())->toBe($first)
            ->and(translations())->not->toContain('zz-boot-cost');
    } finally {
        File::deleteDirectory($directory);
    }
});
