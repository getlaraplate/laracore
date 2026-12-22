<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Override;
use Symfony\Component\Process\Process;

/**
 * The facts of the platform the command is running on.
 */
final readonly class RuntimePlatformFacts implements PlatformFacts
{
    public function __construct(private Application $app, private LocalPackages $local) {}

    #[Override]
    public function phpVersion(): string
    {
        return PHP_VERSION;
    }

    #[Override]
    public function laravelVersion(): string
    {
        return $this->app->version();
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function loadedExtensions(): array
    {
        return array_values(array_map(strtolower(...), get_loaded_extensions()));
    }

    #[Override]
    public function isInstalled(string $package): bool
    {
        return InstalledVersions::isInstalled($package) || $this->local->composerJson($package) !== null;
    }

    #[Override]
    public function ttySupported(): bool
    {
        return Process::isTtySupported();
    }
}
