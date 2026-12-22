<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Contracts;

/**
 * What a module package requires from the other Laraplate packages. A seam, so tests describe the
 * requirements instead of asking Composer.
 */
interface ModuleDependencies
{
    /**
     * The `getlaraplate/*` packages the package requires directly.
     *
     * @return list<string>
     */
    public function requires(string $package): array;
}
