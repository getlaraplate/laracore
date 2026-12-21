<?php

declare(strict_types=1);

namespace Laraplate\Core\Exceptions;

use RuntimeException;

/**
 * Thrown when a generator or maintenance command would write inside a module installed by Composer.
 *
 * `vendor/` is overwritten by every Composer update, so a generated file there would be lost silently.
 */
final class ModuleNotWritableException extends RuntimeException
{
    public static function for(?string $module, string $path): self
    {
        return new self(sprintf(
            'Module "%s" is installed by Composer and cannot be written to (%s). Copy or extend the class in the application instead.',
            $module ?? 'unknown',
            $path,
        ));
    }
}
