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
 * `module.json`, never from its directory.
 */
final class ModuleStatusesStep implements InstallStep
{
    use WritesPlannedFiles;

    private ?PlannedWrite $write = null;

    private bool $createModules = false;

    /**
     * Core's directory, found from this class: in an application Core lives under `vendor/getlaraplate/laracore`.
     */
    private readonly string $core;

    /**
     * @param  list<string>  $packages  Core and the chosen module packages.
     */
    public function __construct(
        private readonly InstallConsole $console,
        private readonly string $basePath,
        private readonly LocalPackages $local,
        private readonly array $packages,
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
        $this->createModules = ! is_dir($this->basePath . '/Modules');
        $file = $this->statusesFile();
        $path = $this->relative($file);
        $before = is_file($file) ? (string) file_get_contents($file) : '';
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

            if ($name === null) {
                $report->instruct(sprintf('%s has no module.json on disk, so its module is not enabled in %s. Install the package, then run php artisan laraplate:install again.', $package, $path));
            } else {
                $statuses[$name] = true;
            }
        }

        if ($statuses !== $current) {
            $this->write = $report->planFile($path, $before, json_encode($statuses, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @throws RuntimeException when the file or the directory cannot be written
     */
    #[Override]
    public function apply(): void
    {
        if ($this->write instanceof PlannedWrite) {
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
        $module = $directory === null || ! is_file($directory . '/module.json') ? null : json_decode((string) file_get_contents($directory . '/module.json'), true);

        return is_array($module) && is_string($module['name'] ?? null) && $module['name'] !== '' ? $module['name'] : null;
    }
}
