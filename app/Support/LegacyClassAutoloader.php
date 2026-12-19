<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

/**
 * Loads a class by the name it had under the old root of a Laraplate module, as an alias of its new name.
 *
 * A job queued or a value cached before the rename names the old class; unserializing it after the rename asks the
 * autoloader for that name. Appended after every other loader, so it runs only for names nothing else could load.
 *
 * One loader per process: register() replaces the one a previous application registered, so the loader on the
 * stack always answers with the resolver of the current application and no older container stays reachable.
 */
final readonly class LegacyClassAutoloader
{
    /**
     * The old root with its separator, checked before anything else: this runs for every class lookup others miss.
     */
    private string $oldPrefix;

    public function __construct(private LegacyModuleNamespace $namespace)
    {
        $this->oldPrefix = LegacyModuleNamespace::OLD_ROOT . '\\';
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

        if ($module === false || ! $this->namespace->appliesTo($module)) {
            return;
        }

        $target = $this->namespace->forward($class);

        // class_exists() also answers for enums, and it autoloads the new name, which never re-enters here.
        if ($target === $class || ! (class_exists($target) || interface_exists($target) || trait_exists($target))) {
            return;
        }

        class_alias($target, $class);
    }
}
