<?php

declare(strict_types=1);

namespace Laraplate\Core\Contracts;

/**
 * Answers every question about where a module's code lives in the PHP namespace tree.
 *
 * The root is whatever the module declares in its own composer.json, so nothing else
 * in the application spells a module namespace by hand.
 */
interface IModuleNamespaceResolver
{
    /**
     * The namespace root of a module, without a trailing separator.
     */
    public function rootOf(string $module): string;

    /**
     * A class name relative to the root of a module, as a fully qualified name without a leading separator.
     */
    public function classIn(string $module, string $relative): string;

    /**
     * The installed module (enabled or not) whose root is the longest prefix of the class.
     */
    public function moduleOfClass(string $class): ?string;

    /**
     * The installed module whose directory contains the path, the innermost one when directories nest. The path need not exist.
     */
    public function moduleOfPath(string $path): ?string;

    /**
     * Forgets whatever it memoised about the installed modules, for when they change in this process.
     */
    public function flush(): void;
}
