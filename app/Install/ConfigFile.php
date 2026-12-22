<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Throwable;

/**
 * Reads what a PHP configuration file returns, the way Laravel loads it, without touching the repository.
 */
final class ConfigFile
{
    /**
     * The array the file returns, or null when it is missing, returns something else or fails.
     *
     * @return array<array-key, mixed>|null
     */
    public static function read(string $file): ?array
    {
        if (! is_file($file)) {
            return null;
        }

        try {
            $value = (static fn (string $path): mixed => require $path)($file);
        } catch (Throwable) {
            return null;
        }

        return is_array($value) ? $value : null;
    }
}
