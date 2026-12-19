<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use Illuminate\Support\Str;
use Laraplate\Core\Console\Concerns\BenchmarksSeedingRun;
use Laraplate\Core\Console\Concerns\ResolvesDevSeedScale;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Nwidart\Modules\Commands\Database\SeedCommand as BaseModuleSeedCommand;
use Nwidart\Modules\Module;
use Nwidart\Modules\Support\Config\GenerateConfigReader;
use Override;
use Symfony\Component\Console\Input\InputOption;

/**
 * Overrides nwidart's `module:seed` to add a `--dev` mode that runs a module's
 * `Dev{Module}DatabaseSeeder` (fake bulk data), honouring the same
 * `--micro` / `--min` / `--mid` / `--max` volume flags as `db:seed --dev`.
 */
final class ModuleSeedCommand extends BaseModuleSeedCommand
{
    use BenchmarksSeedingRun;
    use ResolvesDevSeedScale;

    #[Override]
    public function handle(): int
    {
        return $this->benchmarkSeedingRun(fn (): int => (int) parent::handle());
    }

    #[Override]
    public function moduleSeed(Module $module): void
    {
        if (! $this->option('dev')) {
            parent::moduleSeed($module);

            return;
        }

        $dev_seeder = $this->devSeederClass($module->getName());

        if (! class_exists($dev_seeder)) {
            $this->components->warn("No development seeder found for module [{$module->getName()}] ({$dev_seeder}).");

            return;
        }

        $this->withPublishedDevSeedScale(function () use ($dev_seeder): int {
            $parameters = ['--class' => $dev_seeder];

            if ($this->option('force')) {
                $parameters['--force'] = true;
            }

            return (int) $this->call('db:seed', $parameters);
        });
    }

    /**
     * The master seeder of a module, under the root the module declares:
     * `{root}\Database\Seeders\{Name}DatabaseSeeder` for the default seeder path.
     *
     * @param  string  $name
     */
    #[Override]
    public function getSeederName($name): string // @pest-ignore-type: nwidart declares $name untyped, an override cannot narrow it
    {
        $name = (string) $name;
        $studly = Str::studly($name);
        $path = GenerateConfigReader::read('seeder')->getPath();
        $segments = array_filter(explode('/', is_string($path) ? $path : 'database/seeders'), static fn (string $segment): bool => $segment !== '');
        $namespace = implode('\\', array_map(Str::studly(...), $segments));

        return resolve(IModuleNamespaceResolver::class)->classIn($name, $namespace . '\\' . $studly . 'DatabaseSeeder');
    }

    /**
     * The only place a module's master seeder can be is under the root the module declares.
     *
     * @param  string  $name
     * @return list<string>
     */
    #[Override]
    public function getSeederNames($name): array // @pest-ignore-type: nwidart declares $name untyped, an override cannot narrow it
    {
        return [$this->getSeederName($name)];
    }

    /**
     * @return array<int, array{0: string, 1: string|null, 2: int, 3: string, 4?: mixed}>
     */
    #[Override]
    protected function getOptions(): array
    {
        return array_merge(parent::getOptions(), [
            ['dev', null, InputOption::VALUE_NONE, 'Run the module development seeder (fake data) instead of the production seeder'],
        ], $this->devSeedScaleOptions());
    }

    /**
     * Derive the module's development seeder class from its production one:
     * `{root}\Database\Seeders\CoreDatabaseSeeder` -> `{root}\Database\Seeders\DevCoreDatabaseSeeder`.
     */
    private function devSeederClass(string $moduleName): string
    {
        $studly = Str::studly($moduleName);

        return Str::replaceLast(
            $studly . 'DatabaseSeeder',
            'Dev' . $studly . 'DatabaseSeeder',
            $this->getSeederName($moduleName),
        );
    }
}
