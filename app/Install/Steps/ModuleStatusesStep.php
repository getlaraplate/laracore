<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\ConfigFile;
use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\LocalPackages;
use Laraplate\Core\Install\ModuleCatalog;
use Laraplate\Core\Install\PlannedWrite;
use Laraplate\Core\Install\Steps\Concerns\WritesPlannedFiles;
use Override;
use RuntimeException;

/**
 * Enables Core and the chosen modules in the statuses file of Nwidart's file activator, and creates `Modules/`
 * for the application's own modules. Every other entry of the file is kept. A module's name is read from its
 * `module.json`, never from its directory. A change to an existing file is shown as a diff: the module choice is
 * the consent to it.
 *
 * What it plans is the install's choice for the `modules` table too, which {@see ModuleTableStep} writes: Core and
 * the chosen modules are switched on, and a module on disk with no row gets one with its status in the file.
 */
final class ModuleStatusesStep implements InstallStep
{
    use WritesPlannedFiles;

    private ?PlannedWrite $write = null;

    private bool $createModules = false;

    private bool $fileExisted = false;

    /**
     * @var array<string, bool>
     */
    private array $statuses = [];

    /**
     * @var list<string>
     */
    private array $enabled = [];

    /**
     * Core's directory, found from this class: in an application Core lives under `vendor/getlaraplate/laracore`.
     */
    private readonly string $core;

    /**
     * @param  list<string>  $packages  Core and the chosen module packages.
     * @param  list<string>  $pending  The packages the run requires with Composer before this step runs: under
     *                                 `--pretend` they are not on disk yet.
     */
    public function __construct(
        private readonly InstallConsole $console,
        private readonly string $basePath,
        private readonly LocalPackages $local,
        private readonly array $packages,
        private readonly ModuleCatalog $catalog,
        private readonly array $pending = [],
    ) {
        $this->core = dirname(__DIR__, 3);
    }

    /**
     * @throws RuntimeException when the statuses file holds something other than a JSON object
     */
    #[Override]
    public function plan(InstallReport $report): void
    {
        $this->write = null;
        $this->statuses = [];
        $this->enabled = [];
        $this->createModules = ! is_dir($this->basePath . '/Modules');
        $file = $this->statusesFile();
        $path = $this->relative($file);
        $this->fileExisted = is_file($file);
        $before = $this->fileExisted ? (string) file_get_contents($file) : '';
        $current = $before === '' ? [] : json_decode($before, true);

        if ($this->createModules) {
            $report->describe('Would create Modules/ for the application\'s own modules.');
        }

        if (! is_array($current)) {
            throw new RuntimeException(sprintf('%s is not valid JSON, so no module can be enabled. Fix the file, then run php artisan laraplate:install again.', $path));
        }

        $statuses = $current;

        foreach ($this->packages as $package) {
            $name = $this->moduleName($package);

            if ($name === null && in_array($package, $this->pending, true)) {
                $report->describe(sprintf('Would enable the module of %s in %s once composer require has installed it.', $package, $path));
            } elseif ($name === null) {
                $report->instruct(sprintf('%s has no module.json on disk, so its module is not enabled in %s. Install the package, then run php artisan laraplate:install again.', $package, $path));
            } else {
                $statuses[$name] = true;
                $this->enabled[] = $name;
            }
        }

        if ($statuses !== $current) {
            $this->write = $report->planFile($path, $before, json_encode($statuses, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }

        $this->statuses = $this->tableStatuses($statuses);
    }

    /**
     * The status the last `plan()` gives a module on disk once the statuses file is written, by module name: each
     * Laraplate module and each application module under `Modules/`. It is what the activator seeds a missing row
     * with: active only when the file enables it, and Core always.
     *
     * @return array<string, bool>
     */
    public function statuses(): array
    {
        return $this->statuses;
    }

    /**
     * The names of Core and the chosen modules the last `plan()` found on disk: the modules this run switches on.
     *
     * @return list<string>
     */
    public function enabled(): array
    {
        return $this->enabled;
    }

    /**
     * @throws RuntimeException when the file or the directory cannot be written
     */
    #[Override]
    public function apply(): void
    {
        if ($this->write instanceof PlannedWrite) {
            if ($this->fileExisted) {
                $this->console->lines(explode("\n", mb_rtrim($this->write->diff, "\n")));
            }

            $this->writePlanned($this->write, 'Enabled the chosen modules in');
        }

        if ($this->createModules) {
            if (! mkdir($this->basePath . '/Modules', 0o755, true) && ! is_dir($this->basePath . '/Modules')) {
                throw new RuntimeException('Could not create Modules/.');
            }

            $this->console->info('Created Modules/ for the application\'s own modules');
        }
    }

    /**
     * The status of every module on disk once the file holds these statuses. The file then lists Core, so the
     * activator reads it, and a module it does not list is off.
     *
     * @param  array<array-key, mixed>  $file
     * @return array<string, bool>
     */
    private function tableStatuses(array $file): array
    {
        $statuses = [];

        foreach ([ModuleCatalog::CORE, ...array_keys($this->catalog->optional())] as $package) {
            $name = $this->moduleName($package);

            if ($name !== null) {
                $statuses[$name] = $package === ModuleCatalog::CORE || ($file[$name] ?? false) === true;
            }
        }

        foreach (glob($this->basePath . '/Modules/*/module.json') ?: [] as $manifest) {
            $name = $this->nameIn($manifest);

            if ($name !== null && ! array_key_exists($name, $statuses)) {
                $statuses[$name] = ($file[$name] ?? false) === true;
            }
        }

        return $statuses;
    }

    /**
     * The file Nwidart's file activator reads: as the application's `config/modules.php` sets it, else its default.
     */
    private function statusesFile(): string
    {
        $activators = ConfigFile::read($this->basePath . '/config/modules.php')['activators'] ?? null;
        $file = is_array($activators) && is_array($activators['file'] ?? null) ? ($activators['file']['statuses-file'] ?? null) : null;

        return is_string($file) && $file !== '' ? $file : $this->basePath . '/modules_statuses.json';
    }

    /**
     * The name in the package's `module.json`, or null when the package is not on disk.
     */
    private function moduleName(string $package): ?string
    {
        $directory = $package === ModuleCatalog::CORE ? $this->core : $this->local->directory($package);

        return $directory === null ? null : $this->nameIn($directory . '/module.json');
    }

    /**
     * The name a `module.json` declares, or null when the file is missing or declares none.
     */
    private function nameIn(string $manifest): ?string
    {
        $module = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : null;

        return is_array($module) && is_string($module['name'] ?? null) && $module['name'] !== '' ? $module['name'] : null;
    }
}
