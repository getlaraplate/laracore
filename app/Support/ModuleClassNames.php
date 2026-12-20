<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

use Illuminate\Support\Str;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;

/**
 * Class names derived from where a class sits in a module: its folder, or the place a Core class holds.
 *
 * Every name starts at the root the module declares, read through the namespace resolver, so none of these
 * derivations spells a module namespace by hand.
 */
final readonly class ModuleClassNames
{
    public function __construct(private IModuleNamespaceResolver $resolver) {}

    /**
     * The class a folder of a module holds, or the namespace of the folder when no name is given.
     *
     * The folder is a path relative to the module, as `modules.paths.generator` gives it: the configured app folder
     * is dropped from its start and every other segment is studly-cased, so `app/Models` gives `{root}\Models` and
     * `database/seeders` gives `{root}\Database\Seeders`. The name is appended as it is.
     */
    public function classFromPath(string $module, string $path, string $name = ''): string
    {
        $segments = array_map(Str::studly(...), $this->segmentsBelowAppFolder($path));

        if ($name !== '') {
            $segments[] = $name;
        }

        return $this->resolver->classIn($module, implode('\\', $segments));
    }

    /**
     * The class that holds, in a module or in the application, the place a Core class holds under Core's root:
     * `Laraplate\Core\Models\Pivot\Presettable` in Blog is `{Blog root}\Models\Pivot\Presettable`, in App
     * `App\Models\Pivot\Presettable`.
     */
    public function counterpartOfCoreClass(string $module, string $coreClass): string
    {
        $relative = Str::after($coreClass, $this->resolver->rootOf('Core') . '\\');

        return $module === 'App' ? 'App\\' . $relative : $this->resolver->classIn($module, $relative);
    }

    /**
     * The segments of a path after the configured app folder, which is dropped only as a whole leading part, as
     * Nwidart's PathNamespace::strip_app_folder() does: with `app/`, `app/Models` gives `Models` and `application/X`
     * stays as it is.
     *
     * @return list<string>
     */
    private function segmentsBelowAppFolder(string $path): array
    {
        $app_folder = config('modules.paths.app_folder');
        $app_folder = mb_trim(is_string($app_folder) ? $app_folder : '', '/');

        if ($app_folder !== '' && $path === $app_folder) {
            $path = '';
        } elseif ($app_folder !== '' && str_starts_with($path, $app_folder . '/')) {
            $path = mb_substr($path, mb_strlen($app_folder) + 1);
        }

        return array_values(array_filter(explode('/', $path), static fn (string $segment): bool => $segment !== ''));
    }
}
