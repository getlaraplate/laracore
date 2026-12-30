<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use InvalidArgumentException;
use JsonException;

/**
 * Where the module packages live while they are not on Packagist: the GitHub repository that has the name of the package.
 * Composer reads `repositories` only from the root project, so the application has to add them itself.
 */
final readonly class ModuleRepositories
{
    public function __construct(private ModuleCatalog $catalog) {}

    /**
     * The repository URL of a package of the catalog: `https://github.com/<package>`.
     *
     * @throws InvalidArgumentException when the package is not Core or a module of the catalog
     * @throws JsonException when Core's `composer.json` cannot be read
     */
    public function url(string $package): string
    {
        return 'https://github.com/' . $this->catalog->resolve($package);
    }

    /**
     * One `composer config repositories.<short name> vcs <url>` command per package, in the order given.
     *
     * @param  list<string>  $packages
     *
     * @throws InvalidArgumentException when a package is not Core or a module of the catalog
     * @throws JsonException when Core's `composer.json` cannot be read
     *
     * @return list<string>
     */
    public function configCommands(array $packages): array
    {
        return array_map(
            fn (string $package): string => sprintf('composer config repositories.lara%s vcs %s', $this->catalog->shortName($package), $this->url($package)),
            $packages,
        );
    }
}
