<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Override;
use RuntimeException;

/**
 * Deletes Nwidart's module cache and clears the configuration cache in a child process, so that the next process
 * reads the configuration and the statuses the earlier steps wrote.
 */
final class ClearCachesStep implements InstallStep
{
    private bool $deleteModulesCache = false;

    public function __construct(
        private readonly InstallConsole $console,
        private readonly ProcessRunner $runner,
        private readonly string $basePath,
    ) {}

    #[Override]
    public function plan(InstallReport $report): void
    {
        $this->deleteModulesCache = is_file($this->modulesCache());

        if ($this->deleteModulesCache) {
            $report->describe('Would delete bootstrap/cache/modules.php.');
        }

        $report->describe('Would run: php artisan config:clear');
    }

    /**
     * @throws RuntimeException when the cache cannot be deleted or `config:clear` fails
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

        $result = $this->runner->run([PHP_BINARY, $this->basePath . '/artisan', 'config:clear'], $this->basePath);

        if (! $result->successful()) {
            throw new RuntimeException(sprintf(
                'php artisan config:clear failed with exit code %d: %s',
                $result->exitCode,
                mb_trim($result->errorOutput !== '' ? $result->errorOutput : $result->output),
            ));
        }

        $this->console->info('Cleared the configuration cache');
    }

    private function modulesCache(): string
    {
        return $this->basePath . '/bootstrap/cache/modules.php';
    }
}
