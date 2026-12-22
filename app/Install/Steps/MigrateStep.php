<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps;

use Illuminate\Database\Connection;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallReport;
use Override;
use RuntimeException;

/**
 * Runs the migrations in a child process, `php artisan migrate --force`, which boots with the modules the earlier
 * steps enabled. It runs after a yes, or without asking under `--migrate`; without interaction it runs only with
 * `--migrate`. The question defaults to yes, and to no when existing users get a username. When nothing is pending
 * it does nothing and asks nothing. Migrations left pending fail the run: the earlier steps already rebased the
 * `User` model on Core's, which the application cannot load before Core's columns exist.
 *
 * Before asking it shows what Core's users migration will do to the existing users: how many rows get a username
 * and how many of them an id suffix, from `UsernameBackfill::plan()`, which writes nothing. The migrations run as
 * Laravel runs them, never inside a transaction of this command: on SQLite the rebuild of the users table switches
 * `PRAGMA foreign_keys`, which a transaction ignores. Sanctum's migrations are never published: Core creates the
 * tokens table.
 */
final class MigrateStep implements InstallStep
{
    /**
     * The table Core's users migration fills.
     */
    public const string USERS = 'users';

    /**
     * What an application cannot do while the migrations are pending, said whenever they were not run.
     */
    public const string UNMIGRATED = 'Until then the application cannot load its users: App\\Models\\User extends Core\'s User, which reads columns and tables the migrations add. Keep the application down (php artisan down) until the migrations ran, then run php artisan up.';

    /**
     * @var array{rows: int, suffixed: int}
     */
    private array $backfill = ['rows' => 0, 'suffixed' => 0];

    public function __construct(
        private readonly InstallConsole $console,
        private readonly ProcessRunner $runner,
        private readonly string $basePath,
        private readonly Connection $connection,
        private readonly bool $migrate,
    ) {}

    #[Override]
    public function plan(InstallReport $report): void
    {
        $schema = $this->connection->getSchemaBuilder();
        $this->backfill = $schema->hasTable(self::USERS) && $schema->hasColumn(self::USERS, 'name')
            ? new UsernameBackfill($this->connection)->plan(self::USERS)
            : ['rows' => 0, 'suffixed' => 0];

        if ($this->backfill['rows'] > 0) {
            $report->describe($this->backfillMessage());
        }

        $report->describe('Would run, when migrations are pending: php artisan migrate --force');
    }

    /**
     * @throws RuntimeException when the migrations fail
     */
    #[Override]
    public function apply(): void
    {
        if (! $this->pending()) {
            $this->console->info('Nothing to migrate');

            return;
        }

        if ($this->backfill['rows'] > 0) {
            $this->console->warn($this->backfillMessage());
            $this->console->warn('Back up the database before you migrate: the migrations change the tables the application already has. Keep the application down (php artisan down) until they ran.');
        }

        if (! $this->migrate && ! $this->console->interactive()) {
            $this->console->block('The migrations were not run: the run is not interactive. Run php artisan laraplate:install --migrate, or php artisan migrate. ' . self::UNMIGRATED);

            return;
        }

        // With rows to fill, Enter must not change the tables of a production database: the answer defaults to no.
        if (! $this->migrate && ! $this->console->confirm('Run php artisan migrate --force now?', $this->backfill['rows'] === 0)) {
            $this->console->block('The migrations were not run. Run php artisan migrate when you are ready. ' . self::UNMIGRATED);

            return;
        }

        $stream = function (string $chunk): void {
            $this->console->write($chunk);
        };
        $result = $this->runner->run([PHP_BINARY, $this->basePath . '/artisan', 'migrate', '--force'], $this->basePath, $stream);

        // Both streams were already printed as the child wrote them: the message only names the exit code.
        if (! $result->successful()) {
            throw new RuntimeException(sprintf('php artisan migrate --force failed with exit code %d. Its output is above.', $result->exitCode));
        }

        $this->console->info('Ran the migrations');
    }

    /**
     * Whether a migration is pending, as the exit code of `migrate:status --pending=1` reports it in a child process:
     * 1 when a migration is pending and when the migration table is missing, 0 when none is. Any failure counts as
     * pending, so that `migrate` runs and reports it.
     */
    private function pending(): bool
    {
        return ! $this->runner->run([PHP_BINARY, $this->basePath . '/artisan', 'migrate:status', '--pending=1', '--no-ansi'], $this->basePath)->successful();
    }

    private function backfillMessage(): string
    {
        return sprintf(
            'The users table has %d %s without a username. The migrations give each one a username from its name, never from its email; %d of them %s an id suffix, because another user has the same name.',
            $this->backfill['rows'],
            $this->backfill['rows'] === 1 ? 'row' : 'rows',
            $this->backfill['suffixed'],
            $this->backfill['suffixed'] === 1 ? 'gets' : 'get',
        );
    }
}
