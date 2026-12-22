<?php

declare(strict_types=1);

namespace Laraplate\Core\Overrides;

use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Override;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class ServiceProvider extends BaseServiceProvider
{
    protected string $name;

    protected string $nameLower;

    /**
     * Merges every file of the module's configuration folder and publishes it under the tag `<module>-config`.
     *
     * `config.php` is merged under the module's lowercase name, every other file under its own name, and each is
     * published to the application file of that name, which is the file that wins over it.
     */
    protected function registerConfig(): void
    {
        $folder = config('modules.paths.generator.config.path');
        $configPath = module_path($this->name, is_string($folder) && $folder !== '' ? $folder : 'config');

        if (! is_dir($configPath)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($configPath));

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $relativePath = str_replace($configPath . DIRECTORY_SEPARATOR, '', $file->getPathname());
                $configKey = str_replace([DIRECTORY_SEPARATOR, '.php'], ['.', ''], $relativePath);
                $key = $relativePath === 'config.php' ? $this->nameLower : $configKey;

                $this->publishes([$file->getPathname() => $this->applicationConfigPath($key . '.php')], $this->nameLower . '-config');
                $this->mergeConfigFrom($file->getPathname(), $key);
            }
        }
    }

    /**
     * The path of a file in the application's configuration directory.
     */
    protected function applicationConfigPath(string $file): string
    {
        return config_path($file);
    }

    #[Override]
    /**
     * Merges a module configuration file under `$key`: the application's own file wins for every key it sets.
     *
     * The module's values win over what the repository holds for the key that the application file does not set:
     * the framework defaults, and the defaults a package provider merged before the modules registered (Fortify,
     * Scout). Then the application file `config/<key>.php`, when it exists, wins over both. A list is taken whole.
     *
     * @param  string  $path
     * @param  string  $key
     */
    protected function mergeConfigFrom($path, $key): void // @pest-ignore-type
    {
        if ($this->app instanceof CachesConfiguration && $this->app->configurationIsCached()) {
            return;
        }

        $config = $this->app->make('config');
        $merged = self::fill(require $path, $config->get($key));
        $applicationFile = $this->applicationConfigPath($key . '.php');

        if (is_file($applicationFile)) {
            $merged = self::fill(require $applicationFile, $merged);
        }

        $config->set($key, $merged);
    }

    /**
     * `$primary` wins for every key it sets; `$fallback` fills the keys it lacks, recursively in associative arrays.
     * A list, or an empty array, is a value of its own: it is taken whole from `$primary`. The keys keep the order of
     * `$fallback`, then come those only `$primary` has: guards are tried in order, and `web` stays first.
     */
    private static function fill(mixed $primary, mixed $fallback): mixed
    {
        if (! is_array($primary) || ! is_array($fallback) || array_is_list($primary) || array_is_list($fallback)) {
            return $primary;
        }

        $filled = [];

        foreach ($fallback as $key => $value) {
            $filled[$key] = array_key_exists($key, $primary) ? self::fill($primary[$key], $value) : $value;
        }

        return $filled + $primary;
    }
}
