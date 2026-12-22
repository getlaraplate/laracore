<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Override;
use RuntimeException;
use Throwable;

/**
 * Writes the module statuses the install chose into the `modules` table, when it exists, and flushes the cached
 * statuses. Once that table exists the multi activator reads it instead of `modules_statuses.json`, so the choice
 * must be there too: the chosen modules on, the Laraplate modules not chosen off, the application's own modules as
 * the statuses file has them. The statuses come from {@see ModuleStatusesStep}.
 *
 * The command runs it twice. Before the caches are cleared, so that on a later run that adds a module the child
 * processes that list the routes and migrate already load it; and after the migrations, which create the table on
 * the first run. Without the table it does nothing: the activator then seeds the rows from the statuses file.
 */
final readonly class ModuleTableStep implements InstallStep
{
    public function __construct(
        private InstallConsole $console,
        private ModuleStatusesStep $statuses,
        private bool $afterMigrations,
    ) {}

    #[Override]
    public function plan(InstallReport $report): void
    {
        $report->describe($this->afterMigrations
            ? 'Would write the module statuses into the modules table once the migrations have created it, and flush the cached statuses.'
            : 'Would write the module statuses into the modules table, when it exists already, and flush the cached statuses.');
    }

    /**
     * @throws RuntimeException when the table or the cache cannot be written
     */
    #[Override]
    public function apply(): void
    {
        try {
            $changed = ModuleDatabaseActivator::storeStatuses($this->statuses->statuses());
        } catch (Throwable $exception) {
            throw new RuntimeException(sprintf('Could not write the module statuses into the modules table: %s', $exception->getMessage()), 0, $exception);
        }

        if ($changed === null || $changed === []) {
            return;
        }

        $this->console->info(sprintf(
            'Set in the modules table: %s',
            implode(', ', array_map(static fn (string $name, bool $active): string => $name . ($active ? ' on' : ' off'), array_keys($changed), $changed)),
        ));
    }
}
