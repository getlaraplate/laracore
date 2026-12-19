<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Providers\CoreServiceProvider;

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

/**
 * The cache key the Core provider stores its command list under right now.
 */
function commandCacheKey(): string
{
    $provider = new CoreServiceProvider(app());

    return new ReflectionMethod($provider, 'commandCacheKey')->invoke($provider);
}

it('enables the module statuses cache by default', function (): void {
    expect(config('modules.cache.enabled'))->toBeTrue();
});

it('reads the module statuses from the cache once it is warm', function (): void {
    config()->set('modules.cache.driver', config('cache.default'));
    ModuleDatabaseActivator::flushStatusesCache();
    new ModuleDatabaseActivator(app());

    $table = new Laraplate\Core\Models\Module()->getTable();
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
    $key = commandCacheKey();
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
    $key = commandCacheKey();
    Cache::put($key, ['Laraplate\\Core\\Console\\DeletedCommand'], 3600);

    new ReflectionMethod(CoreServiceProvider::class, 'registerCommands')
        ->invoke(new CoreServiceProvider(app()));

    expect(Cache::get($key))->toBeArray()->not->toContain('Laraplate\\Core\\Console\\DeletedCommand')->not->toBeEmpty();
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

it('lists a command added after the command cache was built without a flush', function (): void {
    $directory = module_path('Core', config('modules.paths.generator.command.path'));
    $file = $directory . DIRECTORY_SEPARATOR . 'ZzBootCostProbeCommand.php';
    $registered = static function (): array {
        $provider = new CoreServiceProvider(app());

        return new ReflectionMethod($provider, 'cachedCommandClasses')->invoke(
            $provider,
            static fn (): array => new ReflectionMethod($provider, 'commandClassesIn')
                ->invoke($provider, config('modules.paths.generator.command.path')),
        );
    };
    $probe = 'Laraplate\\Core\\Console\\ZzBootCostProbeCommand';

    Cache::forget(commandCacheKey());
    expect($registered())->not->toContain($probe);

    file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\nnamespace Laraplate\\Core\\Console;\n\nuse Illuminate\\Console\\Command;\n\nfinal class ZzBootCostProbeCommand extends Command\n{\n    protected \$signature = 'zz:boot-cost-probe';\n}\n");
    touch($directory, time() + 5);

    try {
        require_once $file;
        expect($registered())->toContain($probe);
    } finally {
        unlink($file);
        touch($directory, time());
        Cache::forget(commandCacheKey());
    }
});
