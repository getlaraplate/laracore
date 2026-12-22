<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Contracts\Foundation\Application;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Override;
use RuntimeException;

/**
 * Reads what a package requires from its own `composer.json` when it is on disk, and otherwise asks Composer: `composer show --all --format=json <package>`, whose `requires` object
 * maps each required package to its constraint. A package on disk never costs a process or a network call.
 */
final readonly class ComposerModuleDependencies implements ModuleDependencies
{
    public function __construct(private ProcessRunner $runner, private Application $app, private LocalPackages $local) {}

    /**
     * @throws RuntimeException when Composer fails or does not answer with JSON
     *
     * @return list<string>
     */
    #[Override]
    public function requires(string $package): array
    {
        $json = $this->local->composerJson($package);

        if ($json !== null) {
            return $this->laraplatePackages(is_array($json['require'] ?? null) ? $json['require'] : []);
        }

        $result = $this->runner->run(['composer', 'show', '--all', '--format=json', $package], $this->app->basePath());

        if (! $result->successful()) {
            throw new RuntimeException(sprintf('Composer could not describe %s (exit code %d): %s', $package, $result->exitCode, mb_trim($result->errorOutput !== '' ? $result->errorOutput : $result->output)));
        }

        $show = json_decode($result->output, true);

        if (! is_array($show)) {
            throw new RuntimeException(sprintf('Composer returned something other than JSON for %s.', $package));
        }

        return $this->laraplatePackages(is_array($show['requires'] ?? null) ? $show['requires'] : []);
    }

    /**
     * @param  array<array-key, mixed>  $requires
     * @return list<string>
     */
    private function laraplatePackages(array $requires): array
    {
        return array_values(array_filter(array_keys($requires), static fn (mixed $name): bool => is_string($name) && str_starts_with($name, ModuleCatalog::PREFIX)));
    }
}
