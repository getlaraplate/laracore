<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use InvalidArgumentException;
use JsonException;

/**
 * Where the module packages live while they are not on Packagist: the GitHub repository that has the name of the package.
 * Composer reads `repositories` only from the root project, so the application has to add them itself.
 *
 * Each repository is added with `no-api`: Composer then clones it instead of asking the GitHub API for every tag, and
 * the API allows 60 requests an hour without a token, which the tags of eight repositories use up.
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
     * One `composer config repositories.<short name> '<json>'` command per package, in the order given: a `vcs` repository with `no-api`.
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
            fn (string $package): string => sprintf(
                "composer config repositories.lara%s '%s'",
                $this->catalog->shortName($package),
                json_encode(['type' => 'vcs', 'url' => $this->url($package), 'no-api' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ),
            $packages,
        );
    }
}
