<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

use Illuminate\Support\Str;
use JsonException;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;
use Override;

/**
 * Reads the namespace root each module declares in its own composer.json.
 *
 * A singleton: roots, class lookups and module directories are memoised in the instance because
 * class_module() runs for every model table lookup. They are facts about the
 * installed code, not about a request, so they are safe to share across the
 * requests of a long-lived worker. flush() forgets them; Core calls it when Nwidart
 * reports a module created or deleted.
 */
final class ModuleNamespaceResolver implements IModuleNamespaceResolver
{
    /**
     * Module name, as the installed module spells it, => root.
     *
     * @var array<string, string>
     */
    private array $roots = [];

    /**
     * @var array<string, string|null>
     */
    private array $classModules = [];

    /**
     * Module name => real directory, in the order the repository lists the modules.
     *
     * @var array<string, string>|null
     */
    private ?array $directories = null;

    public function __construct(private readonly RepositoryInterface $modules) {}

    /**
     * The memo is keyed by the name the installed module has, so `cms` and `CMS` share one entry and one answer.
     */
    #[Override]
    public function rootOf(string $module): string
    {
        if (isset($this->roots[$module])) {
            return $this->roots[$module];
        }

        $installed = $this->modules->all()[mb_strtolower($module)] ?? null;
        $name = $installed?->getName() ?? $module;

        if (isset($this->roots[$name])) {
            return $this->roots[$name];
        }

        return $this->roots[$name] = ($installed === null ? null : $this->declaredRoot($installed)) ?? $this->fallbackRoot($name);
    }

    #[Override]
    public function classIn(string $module, string $relative): string
    {
        return $this->rootOf($module) . '\\' . mb_ltrim($relative, '\\');
    }

    #[Override]
    public function moduleOfClass(string $class): ?string
    {
        $class = mb_ltrim($class, '\\');

        if (array_key_exists($class, $this->classModules)) {
            return $this->classModules[$class];
        }

        $found = null;
        $length = 0;

        foreach ($this->modules->all() as $module) {
            $name = $module->getName();
            $root = $this->rootOf($name) . '\\';

            if ($length < mb_strlen($root) && str_starts_with($class, $root)) {
                $found = $name;
                $length = mb_strlen($root);
            }
        }

        return $this->classModules[$class] = $found;
    }

    #[Override]
    public function moduleOfPath(string $path): ?string
    {
        $real = realpath($path);
        $path = $real === false ? $path : $real;
        $found = null;
        $length = 0;

        // The innermost directory wins: a module may sit inside another's directory, as the vendor-layout fixture does.
        foreach ($this->directories() as $name => $directory) {
            if ($length < mb_strlen($directory) && str_starts_with($path, $directory . DIRECTORY_SEPARATOR)) {
                $found = $name;
                $length = mb_strlen($directory);
            }
        }

        return $found;
    }

    /**
     * Forgets every memoised root, class lookup and module directory.
     */
    #[Override]
    public function flush(): void
    {
        $this->roots = [];
        $this->classModules = [];
        $this->directories = null;
    }

    /**
     * @return array<string, string>
     */
    private function directories(): array
    {
        if ($this->directories !== null) {
            return $this->directories;
        }

        $directories = [];

        foreach ($this->modules->all() as $module) {
            $directories[$module->getName()] = $this->directoryOf($module);
        }

        return $this->directories = $directories;
    }

    private function directoryOf(Module $module): string
    {
        $path = $module->getPath();
        $real = realpath($path);

        return mb_rtrim($real === false ? $path : $real, '/\\');
    }

    private function fallbackRoot(string $module): string
    {
        $namespace = config('modules.namespace', 'Modules');

        return (is_string($namespace) ? $namespace : 'Modules') . '\\' . Str::studly($module);
    }

    private function declaredRoot(Module $module): ?string
    {
        $file = $module->getPath() . '/composer.json';

        if (! is_file($file)) {
            return null;
        }

        try {
            $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        $autoload = is_array($decoded) ? ($decoded['autoload'] ?? null) : null;
        $mappings = is_array($autoload) ? ($autoload['psr-4'] ?? null) : null;

        if (! is_array($mappings)) {
            return null;
        }

        $app_folder = config('modules.paths.app_folder', 'app/');
        $app_folder = mb_trim(is_string($app_folder) ? $app_folder : 'app/', '/');

        // A prefix maps to one folder or to a list of folders: the root is the prefix of the app folder.
        foreach ($mappings as $prefix => $directories) {
            foreach (is_array($directories) ? $directories : [$directories] as $directory) {
                if (is_string($directory) && $app_folder === mb_trim($directory, '/')) {
                    return mb_rtrim((string) $prefix, '\\');
                }
            }
        }

        return null;
    }
}
