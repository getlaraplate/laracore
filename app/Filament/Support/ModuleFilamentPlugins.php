<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Support;

use Filament\Contracts\Plugin;
use Illuminate\Support\Facades\Log;
use Laraplate\Core\Support\ModuleClassNames;
use Nwidart\Modules\Contracts\RepositoryInterface;
use ReflectionClass;
use ReflectionMethod;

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

    /**
     * The plugin a file holds, built through its static `make()` as coolsam builds it, else through its constructor.
     *
     * A class that cannot be built without arguments is skipped with a warning, so one plugin never stops the panel.
     */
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

        $make = $reflection->hasMethod('make') && $reflection->getMethod('make')->isStatic() ? $reflection->getMethod('make') : null;
        $builder = $make ?? $reflection->getConstructor();

        if ($builder instanceof ReflectionMethod && $builder->getNumberOfRequiredParameters() > 0) {
            Log::warning(sprintf('Skipped the Filament plugin %s of module %s: %s() has required parameters.', $class, $module, $builder->getName()), [
                'class' => $class,
                'module' => $module,
            ]);

            return null;
        }

        if ($make instanceof ReflectionMethod) {
            $made = $make->invoke(null);

            return $made instanceof Plugin ? $made : null;
        }

        return $reflection->newInstance();
    }
}
