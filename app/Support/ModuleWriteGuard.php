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

        while (! file_exists($existing)) {
            $parent = dirname($existing);

            if ($parent === $existing) {
                break;
            }

            $existing = $parent;
        }

        $real = realpath($existing);
        $normalised = str_replace('\\', '/', $real === false ? $existing : $real);

        return str_contains(mb_rtrim($normalised, '/') . '/', '/vendor/');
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
