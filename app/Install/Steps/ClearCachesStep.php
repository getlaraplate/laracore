<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\ConfigFile;
use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\ProcessResult;
use Override;
use RuntimeException;

/**
 * Deletes Nwidart's module cache and clears the configuration and route caches in child processes, so that the next
 * process reads the configuration, the statuses and the routes the earlier steps enabled: a cached route list would
 * hide Laraplate's routes from the clash check and keep serving the old ones. With the Laraplate panel enabled in the
 * application's `config/laraplate.php`, it then publishes the panel assets with `php artisan filament:assets`; a
 * failure there is only a warning, because the panel works once the assets are published, and the command repeats it
 * when the run ends. So it repeats, when the application had a cached configuration or route list, that
 * `php artisan optimize` has to run again: a rerun on production, to add a module, leaves it uncached otherwise.
 */
final class ClearCachesStep implements InstallStep
{
    /**
     * The cache clearing commands, with what each says when it is done.
     */
    private const array CLEAR = [
        'config:clear' => 'Cleared the configuration cache',
        'route:clear' => 'Cleared the route cache',
    ];

    /**
     * The caches `php artisan optimize` writes that the run clears, relative to the base path.
     */
    private const array OPTIMIZED = ['bootstrap/cache/config.php', 'bootstrap/cache/routes-v7.php'];

    private bool $deleteModulesCache = false;

    /**
     * Whether the application ran with a cached configuration or route list, which the run clears.
     */
    private bool $wasOptimized = false;

    public function __construct(
        private readonly InstallConsole $console,
        private readonly ProcessRunner $runner,
        private readonly string $basePath,
    ) {}

    #[Override]
    public function plan(InstallReport $report): void
    {
        $this->deleteModulesCache = is_file($this->modulesCache());
        $this->wasOptimized = array_filter(self::OPTIMIZED, fn (string $file): bool => is_file($this->basePath . '/' . $file)) !== [];

        if ($this->deleteModulesCache) {
            $report->describe('Would delete bootstrap/cache/modules.php.');
        }

        foreach (array_keys(self::CLEAR) as $command) {
            $report->describe('Would run: php artisan ' . $command);
        }

        $report->describe('Would run, when the Laraplate panel is enabled in config/laraplate.php: php artisan filament:assets');
    }

    /**
     * @throws RuntimeException when the cache cannot be deleted or a cache cannot be cleared
     */
    #[Override]
    public function apply(): void
    {
        if ($this->deleteModulesCache) {
            if (! unlink($this->modulesCache())) {
                throw new RuntimeException('Could not delete bootstrap/cache/modules.php.');
            }

            $this->console->info('Deleted bootstrap/cache/modules.php');
        }

        foreach (self::CLEAR as $command => $done) {
            $result = $this->artisan($command);

            if (! $result->successful()) {
                throw new RuntimeException(sprintf(
                    'php artisan %s failed with exit code %d: %s',
                    $command,
                    $result->exitCode,
                    mb_trim($result->errorOutput !== '' ? $result->errorOutput : $result->output),
                ));
            }

            $this->console->info($done);
        }

        if ($this->wasOptimized) {
            $this->console->remind('The application ran with a cached configuration or route list, which this run cleared. Run php artisan optimize again once the install is done, as your deploy does.');
        }

        if ($this->panelEnabled()) {
            $this->publishPanelAssets();
        }
    }

    /**
     * Whether the application's `config/laraplate.php`, as the configuration step left it, enables the panel.
     */
    private function panelEnabled(): bool
    {
        $panel = ConfigFile::read($this->basePath . '/config/laraplate.php')['panel'] ?? null;

        return is_array($panel) && ($panel['enabled'] ?? false) === true;
    }

    private function publishPanelAssets(): void
    {
        $result = $this->artisan('filament:assets');

        if ($result->successful()) {
            $this->console->info('Published the panel assets');

            return;
        }

        $detail = mb_trim($result->errorOutput !== '' ? $result->errorOutput : $result->output);

        $this->console->remind(sprintf(
            'The panel assets were not published: php artisan filament:assets failed with exit code %d%s. Run it again once the error is fixed.',
            $result->exitCode,
            $detail === '' ? '' : ': ' . $detail,
        ));
    }

    private function artisan(string $command): ProcessResult
    {
        return $this->runner->run([PHP_BINARY, $this->basePath . '/artisan', $command], $this->basePath);
    }

    private function modulesCache(): string
    {
        return $this->basePath . '/bootstrap/cache/modules.php';
    }
}
