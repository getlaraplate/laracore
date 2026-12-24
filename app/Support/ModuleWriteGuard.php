<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Exceptions\ModuleNotWritableException;

/**
 * Keeps generators out of the modules Composer installs: a file written into `vendor/` is overwritten by
 * the next update. A path is in a vendor module when it has a `vendor` directory among its segments.
 */
final readonly class ModuleWriteGuard
{
    public function __construct(private IModuleNamespaceResolver $modules) {}

    /**
     * Whether the path, existing or not, lies below a `vendor` directory. The nearest existing parent is
     * resolved first, so a symlinked or relative path is judged by where it really is.
     */
    public function isInsideVendor(string $path): bool
    {
        $existing = $path;
        $missing = '';

        while (! file_exists($existing)) {
            $parent = dirname($existing);

            if ($parent === $existing) {
                break;
            }

            $missing = '/' . basename($existing) . $missing;
            $existing = $parent;
        }

        $real = realpath($existing);
        $normalised = mb_rtrim(str_replace('\\', '/', ($real === false ? $existing : $real) . $missing), '/') . '/';
        $base = realpath(base_path());

        // Only the part below the application counts: an application inside a directory called vendor is writable.
        if ($base !== false) {
            $base = mb_rtrim(str_replace('\\', '/', $base), '/') . '/';
            $normalised = str_starts_with($normalised, $base) ? '/' . mb_substr($normalised, mb_strlen($base)) : $normalised;
        }

        return str_contains($normalised, '/vendor/');
    }

    /**
     * @throws ModuleNotWritableException when the path is inside a module installed by Composer
     */
    public function assertWritable(string $path): void
    {
        if (! $this->isInsideVendor($path)) {
            return;
        }

        throw ModuleNotWritableException::for($this->modules->moduleOfPath($path), $path);
    }
}
