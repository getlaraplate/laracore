<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Support;

use Filament\Contracts\Plugin;
use Laraplate\Core\Support\ModuleClassNames;
use Nwidart\Modules\Contracts\RepositoryInterface;
use ReflectionClass;

/**
 * The Filament plugins of the enabled modules, found through the module repository.
 *
 * Coolsam's own discovery globs `Modules/`, so a module installed under `vendor/getlaraplate/` would never reach
 * the panel through it. This reads each enabled module's own path instead, wherever the module lives.
 */
final readonly class ModuleFilamentPlugins
{
    public function __construct(
        private RepositoryInterface $modules,
        private ModuleClassNames $classNames,
    ) {}

    /**
     * One plugin instance for every `*Plugin.php` of the Filament folder of each enabled module.
     *
     * @return list<Plugin>
     */
    public function forEnabledModules(): array
    {
        $folder = $this->filamentFolder();
        $plugins = [];

        foreach ($this->modules->allEnabled() as $module) {
            $files = glob(mb_rtrim($module->getPath(), '/') . '/' . $folder . '/*Plugin.php');

            foreach ($files === false ? [] : $files as $file) {
                $plugin = $this->build($module->getName(), $folder, $file);

                if ($plugin instanceof Plugin) {
                    $plugins[] = $plugin;
                }
            }
        }

        return $plugins;
    }

    /**
     * The generator path of Filament, relative to a module.
     */
    private function filamentFolder(): string
    {
        $path = config('modules.paths.generator.filament.path');

        return mb_trim(is_string($path) && $path !== '' ? $path : 'app/Filament', '/');
    }

    private function build(string $module, string $folder, string $file): ?Plugin
    {
        $class = $this->classNames->classFromPath($module, $folder, basename($file, '.php'));

        if (! class_exists($class) || ! is_subclass_of($class, Plugin::class)) {
            return null;
        }

        $reflection = new ReflectionClass($class);

        if (! $reflection->isInstantiable()) {
            return null;
        }

        if ($reflection->hasMethod('make') && $reflection->getMethod('make')->isStatic()) {
            $made = $reflection->getMethod('make')->invoke(null);

            return $made instanceof Plugin ? $made : null;
        }

        return $reflection->newInstance();
    }
}
