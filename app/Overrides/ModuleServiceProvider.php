<?php

declare(strict_types=1);

namespace Laraplate\Core\Overrides;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Translation\Translator;
use Laraplate\Core\Cache\CacheManager;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Exceptions\ConfigurationException;
use Laraplate\Core\Support\ModuleNamespaceResolver;
use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\Traits\PathNamespace;
use Override;
use ReflectionClass;
use Throwable;

class ModuleServiceProvider extends ServiceProvider
{
    use PathNamespace;

    /**
     * Boot the application events.
     */
    public function boot(): void
    {
        $this->registerCommands();
        $this->registerCommandSchedules();
        $this->registerTranslations();
        $this->registerViews();
        $this->loadMigrationsFrom(module_path($this->name, 'database/migrations'));
    }

    public function register(): void
    {
        // The same singleton CoreServiceProvider binds: an application module may register before Core, and its
        // namespaces come from the resolver too.
        $this->app->singletonIf(IModuleNamespaceResolver::class, ModuleNamespaceResolver::class);

        $this->assertRequiredModulesEnabled();

        $this->registerConfig();

        $namespace = $this->providerNamespace();

        $this->app->register($namespace . '\\EventServiceProvider');
        $this->app->register($namespace . '\\RouteServiceProvider');
    }

    /**
     * Register translations on Laravel's default namespace (filename = group prefix).
     *
     * Module-specific strings belong in lang/{locale}/{module}.php (e.g. core.php).
     * Shared Laravel groups (validation, auth, pagination, …) use their standard filenames.
     */
    public function registerTranslations(): void
    {
        $langPath = $this->getResourcePath('lang');

        if (is_dir($langPath)) {
            $this->registerDefaultTranslationPath($langPath);
            $this->loadJsonTranslationsFrom($langPath);
        } else {
            $lang_path = module_path($this->name, 'lang');

            if (is_dir($lang_path)) {
                $this->registerDefaultTranslationPath($lang_path);
                $this->loadJsonTranslationsFrom($lang_path);
            }
        }
    }

    /**
     * Get the services provided by the provider.
     */
    #[Override]
    public function provides(): array
    {
        return [];
    }

    /**
     * Register views.
     */
    public function registerViews(): void
    {
        $viewPath = $this->getResourcePath('views');
        $sourcePath = module_path($this->name, 'resources/views');

        // A module without views (no resources/views folder) registers no view path: `view:cache`
        // walks every registered path and aborts on one that does not exist.
        $hasViews = is_dir($sourcePath);

        if ($hasViews) {
            $this->publishes([$sourcePath => $viewPath], ['views', $this->nameLower . '-module-views']);
        }

        $this->loadViewsFrom(array_merge($this->getPublishableViewPaths(), $hasViews ? [$sourcePath] : []), $this->nameLower);

        Blade::componentNamespace($this->componentNamespace(), $this->nameLower);

        // Anonymous components: <x-cms::layouts.master> resolves to the module's own
        // resources/views/layouts/master.blade.php. componentNamespace() above only covers
        // class-based components, and the default anonymous lookup expects a components/
        // subfolder, so without this a module's anonymous component views cannot be compiled
        // and `php artisan view:cache` fails on them.
        if ($hasViews) {
            Blade::anonymousComponentPath($sourcePath, $this->nameLower);
        }
    }

    /**
     * Every non-Core module requires Core, plus each module listed in its `module.json` "requires".
     * All must be enabled, or the application is misconfigured — fail loud at registration rather than
     * with an obscure error the first time the missing dependency is touched.
     */
    protected function assertRequiredModulesEnabled(): void
    {
        if ($this->name === 'Core') {
            return;
        }

        throw_unless(Module::find('Core'), ConfigurationException::class, 'Core is required and must be enabled');

        $requires = Module::find($this->name)->get('requires', []);

        foreach ((is_array($requires) ? $requires : []) as $required) {
            if (! is_string($required) || $required === 'Core') {
                continue;
            }

            throw_unless(
                Module::find($required),
                ConfigurationException::class,
                "The {$this->name} module requires the {$required} module, which must be enabled.",
            );
        }
    }

    protected function registerDefaultTranslationPath(string $lang_path): void
    {
        $this->callAfterResolving('translator', function (Translator $translator) use ($lang_path): void {
            $translator->addPath($lang_path);
        });
    }

    /**
     * Register commands in the format of Command::class.
     */
    protected function registerCommands(): void
    {
        $this->commands($this->cachedCommandClasses(function (): array {
            $module_commands_subpath = config('modules.paths.generator.command.path');

            return $this->commandClassesIn(is_string($module_commands_subpath) ? $module_commands_subpath : 'app/Console');
        }));
    }

    /**
     * The command classes of this module, scanned from the filesystem at most once an hour per state of the command directory.
     *
     * Commands are only needed by Artisan, so a web request neither scans nor reads the cache. A cached list
     * naming a class that no longer exists is rescanned and overwritten; an unreachable cache falls back to the scan.
     *
     * @param  Closure(): list<string>  $scan
     * @return list<string>
     */
    protected function cachedCommandClasses(Closure $scan): array
    {
        if (! $this->app->runningInConsole()) {
            return [];
        }

        $key = $this->commandCacheKey();

        try {
            $cached = Cache::get($key);

            if (is_array($cached) && array_all($cached, static fn (mixed $class): bool => is_string($class) && class_exists($class))) {
                /** @var list<string> */
                return $cached;
            }
        } catch (Throwable) {
            return $scan();
        }

        $classes = $scan();

        try {
            Cache::put($key, $classes, 3600);
        } catch (Throwable) {
            // The scan result is still valid for this boot.
        }

        return $classes;
    }

    /**
     * The cache key of the command list, ending in the modification time of the scanned command directory:
     * adding or removing a command file changes it, so a new command is listed without a cache flush.
     */
    protected function commandCacheKey(): string
    {
        $directory = module_path($this->name, (string) config('modules.paths.generator.command.path'));

        clearstatcache(true, $directory);
        $modifiedAt = is_dir($directory) ? filemtime($directory) : false;

        return CacheManager::key('modules', 'commands', $this->name, (string) ($modifiedAt === false ? 0 : $modifiedAt));
    }

    /**
     * The namespace of the module's service providers, under the root the module declares.
     */
    protected function providerNamespace(): string
    {
        return $this->namespaceOfAppPath('provider');
    }

    /**
     * The namespace of the module's class-based Blade components, under the root the module declares.
     */
    protected function componentNamespace(): string
    {
        return $this->namespaceOfAppPath('component-class');
    }

    /**
     * The console command classes declared in a folder of the module, such as `app/Console`.
     *
     * @return list<string>
     */
    protected function commandClassesIn(string $commandsSubpath): array
    {
        $files = glob(module_path($this->name, $commandsSubpath . DIRECTORY_SEPARATOR . '*.php')) ?: [];

        $classes = array_map(
            fn (string $file): string => $this->moduleClass($commandsSubpath, basename($file, '.php')),
            $files,
        );

        // Only return real console commands. This prevents helper or test-only
        // classes under the Console namespace from being registered and causing
        // type errors when Artisan boots.
        return array_values(array_filter(
            $classes,
            static fn (string $class): bool => is_subclass_of($class, Command::class)
                && (new ReflectionClass($class))->isInstantiable(),
        ));
    }

    /**
     * Register command Schedules.
     */
    protected function registerCommandSchedules(): void
    {
        // Register inside `if ($this->app->runningInConsole())`: the scheduler only runs from Artisan.
        // $this->app->booted(function () {
        //     $schedule = $this->app->make(Schedule::class);
        //     $schedule->command('inspire')->hourly();
        // });
    }

    /**
     * The namespace of a generator path of `modules.paths.generator` (for example `app/Providers`), under the module root.
     */
    private function namespaceOfAppPath(string $generator): string
    {
        $path = config("modules.paths.generator.{$generator}.path");

        return $this->moduleClass(is_string($path) ? $path : '');
    }

    /**
     * A class name inside the module: the root it declares, then the namespace of a path below the app folder.
     */
    private function moduleClass(string $path, string ...$segments): string
    {
        $segments = [$this->path_namespace($this->strip_app_folder($path)), ...$segments];
        $relative = implode('\\', array_filter($segments, static fn (string $segment): bool => $segment !== ''));

        return $this->app->make(IModuleNamespaceResolver::class)->classIn($this->name, $relative);
    }

    private function getResourcePath(string $prefix): string
    {
        return resource_path($prefix . '/modules/' . $this->nameLower);
    }

    private function getPublishableViewPaths(): array
    {
        $paths = [];

        foreach (config('view.paths') as $path) {
            if (is_dir($path . '/modules/' . $this->nameLower)) {
                $paths[] = $path . '/modules/' . $this->nameLower;
            }
        }

        return $paths;
    }
}
