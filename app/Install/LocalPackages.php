<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Composer\InstalledVersions;
use Illuminate\Contracts\Foundation\Application;
use OutOfBoundsException;

/**
 * Finds a package's own `composer.json` on disk, with no process and no network: in the install path Composer
 * recorded, or, on the development host where the modules are replaced, in the checkout under `Modules/`.
 */
final readonly class LocalPackages
{
    public function __construct(private Application $app) {}

    /**
     * The decoded `composer.json` of the package, or null when it is not on disk.
     *
     * @return array<string, mixed>|null
     */
    public function composerJson(string $package): ?array
    {
        $directory = $this->directory($package);

        if ($directory === null) {
            return null;
        }

        /** @var array<string, mixed> */
        return json_decode((string) file_get_contents($directory . '/composer.json'), true);
    }

    /**
     * The directory that holds the package's `composer.json`, or null when it is not on disk.
     */
    public function directory(string $package): ?string
    {
        foreach ($this->candidates($package) as $file) {
            $json = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

            if (is_array($json) && ($json['name'] ?? null) === $package) {
                return dirname($file);
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function candidates(string $package): array
    {
        $files = [];

        try {
            $path = InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;
        } catch (OutOfBoundsException) {
            $path = null;
        }

        if (is_string($path)) {
            $files[] = $path . '/composer.json';
        }

        return [...$files, ...glob($this->app->basePath('Modules') . '/*/composer.json') ?: []];
    }
}
