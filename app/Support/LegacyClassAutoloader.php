<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

use Closure;
use Illuminate\Container\Container;

/**
 * Loads a class by the name it had under the old root of a Laraplate module, as an alias of its new name.
 *
 * A job queued or a value cached before the rename names the old class; unserializing it after the rename asks the
 * autoloader for that name. Appended after every other loader, so it runs only for names nothing else could load.
 *
 * One loader per process: register() replaces the one a previous application registered. The application's loader
 * reads the namespace map through the current container at each lookup (throughContainer()), so it holds no container
 * and still answers after the container is rebuilt, as tests do.
 */
final readonly class LegacyClassAutoloader
{
    /**
     * The old root with its separator, checked before anything else: this runs for every class lookup others miss.
     */
    private string $oldPrefix;

    /**
     * @param  Closure(): ?LegacyModuleNamespace  $namespace  the namespace map to answer with, or null for none
     */
    public function __construct(private Closure $namespace)
    {
        $this->oldPrefix = LegacyModuleNamespace::OLD_ROOT . '\\';
    }

    /**
     * A loader that asks the current container for the namespace map at each lookup and keeps no container reachable.
     * It aliases nothing while the current container has no map bound.
     */
    public static function throughContainer(): self
    {
        return new self(static function (): ?LegacyModuleNamespace {
            $container = Container::getInstance();

            return $container->bound(LegacyModuleNamespace::class) ? $container->make(LegacyModuleNamespace::class) : null;
        });
    }

    /**
     * A loader that always answers with the given namespace map.
     */
    public static function using(LegacyModuleNamespace $namespace): self
    {
        return new self(static fn (): LegacyModuleNamespace => $namespace);
    }

    /**
     * Appends this loader to the autoload stack, in place of any legacy loader registered before it.
     */
    public function register(): void
    {
        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof self) {
                spl_autoload_unregister($loader);
            }
        }

        spl_autoload_register([$this, 'load']);
    }

    /**
     * Aliases an old class name to its new name when the class, interface, trait or enum under the new name exists.
     */
    public function load(string $class): void
    {
        if (! str_starts_with($class, $this->oldPrefix)) {
            return;
        }

        $module = mb_strstr(mb_substr($class, mb_strlen($this->oldPrefix)), '\\', true);
        $namespace = ($this->namespace)();

        if ($module === false || ! $namespace instanceof LegacyModuleNamespace || ! $namespace->appliesTo($module)) {
            return;
        }

        $target = $namespace->forward($class);

        // class_exists() also answers for enums, and it autoloads the new name, which never re-enters here.
        if ($target === $class || ! (class_exists($target) || interface_exists($target) || trait_exists($target))) {
            return;
        }

        class_alias($target, $class);
    }
}
