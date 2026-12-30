<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Console;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\multiselect;

use ErrorException;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\LostConnectionException;
use InvalidArgumentException;
use JsonException;
use Laraplate\Core\Install\Contracts\InstallStep;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\InstallPreflight;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\LocalPackages;
use Laraplate\Core\Install\ModuleCatalog;
use Laraplate\Core\Install\ModuleRepositories;
use Laraplate\Core\Install\PackageNotFound;
use Laraplate\Core\Install\Steps\ApplicationRoutesStep;
use Laraplate\Core\Install\Steps\ClearCachesStep;
use Laraplate\Core\Install\Steps\ComposerScriptsStep;
use Laraplate\Core\Install\Steps\ConfigurationStep;
use Laraplate\Core\Install\Steps\MigrateStep;
use Laraplate\Core\Install\Steps\ModuleStatusesStep;
use Laraplate\Core\Install\Steps\ModuleTableStep;
use Laraplate\Core\Install\Steps\RouteConflictsStep;
use Laraplate\Core\Install\Steps\UserModelStep;
use Laraplate\Core\Install\UserModelPatcher;
use Laraplate\Core\Overrides\Command;
use Override;
use PDOException;
use RuntimeException;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Set up Laraplate in the host application: choose modules, publish files, migrate and prepare the first user.
 */
final class InstallCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    #[Override]
    protected $signature = 'laraplate:install
        {--modules= : Comma-separated module names to enable}
        {--pretend : Show what would change without writing anything}
        {--migrate : Run the migrations without asking, also without interaction}
        {--patch-user : Rebase App\\Models\\User on Core\'s User and point the auth provider at it without asking, unless the model overrides something of Core\'s User the change cannot merge}
        {--continue : Resume an interrupted installation}';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Set up Laraplate in this application <fg=green>(⚡ Laraplate\Core)</fg=green>';

    /**
     * Execute the console command.
     */
    public function handle(
        Application $app,
        PlatformFacts $facts,
        ConnectionResolverInterface $connections,
        ProcessRunner $runner,
        ModuleCatalog $catalog,
        ModuleDependencies $dependencies,
        LocalPackages $local,
        Repository $config,
        ModuleRepositories $repositories,
    ): int {
        $connection = $connections->connection();

        if (! $connection instanceof Connection) {
            $this->components->error('The default database connection is not a Laravel database connection.');

            return self::FAILURE;
        }

        $preflight = new InstallPreflight($facts, $connection->getSchemaBuilder(), $app->basePath(), $app->databasePath('migrations'));
        $reasons = $preflight->check();

        if ($reasons !== []) {
            foreach ($reasons as $reason) {
                $this->components->error($reason);
            }

            return self::FAILURE;
        }

        $report = new InstallReport();

        try {
            $packages = $this->option('continue')
                ? $this->requestedPackages($catalog)
                : $this->resolveWithRequirements($dependencies, $catalog, $this->chooseModules($catalog, $facts));
        } catch (PackageNotFound $exception) {
            return $this->failWithRepositories($exception, $catalog, $repositories, $local);
        } catch (ErrorException|InvalidArgumentException|JsonException|RuntimeException $exception) {
            return $this->failWith($exception, $connection);
        }

        $missing = [];

        if (! $this->option('continue')) {
            $missing = array_values(array_filter($packages, static fn (string $package): bool => ! $facts->isInstalled($package)));

            if ($this->option('pretend')) {
                $this->planRequire($report, $facts, $app, $packages, $missing);
            } elseif ($missing !== []) {
                return $this->requirePackages($runner, $facts, $app, $packages, $missing);
            } else {
                $this->components->info('Every chosen package is already installed.');
            }
        }

        $console = new InstallConsole($this->output, $this->input->isInteractive() && ! $this->option('pretend'));

        foreach ($preflight->warnings($packages) as $warning) {
            $console->warn($warning);
        }

        if (! $this->option('pretend') && $this->hasUsers($connection)) {
            $console->warn('The users table has rows. Put the application down (php artisan down) before you go on: from the change to App\\Models\\User until the migrations ran, it cannot load its users.');
        }

        try {
            foreach ($this->steps($app, $runner, $local, $catalog, $config, $console, $packages, $missing, $connection) as $step) {
                $mark = $report->mark();
                $step->plan($report);

                if ($this->option('pretend')) {
                    continue;
                }

                $step->apply();

                foreach ($report->instructionsSince($mark) as $instruction) {
                    $console->warn($instruction['message']);
                    $console->lines($instruction['snippet']);
                }
            }
        } catch (ErrorException|JsonException|RuntimeException $exception) {
            return $this->failWith($exception, $connection);
        }

        $reminders = $console->reminders();

        if ($reminders !== []) {
            $this->components->warn($console->blocked()
                ? 'Laraplate is not ready: the application does not work until this is done:'
                : 'Laraplate is installed, with this left to do:');

            foreach ($reminders as $reminder) {
                $console->warn($reminder);
            }
        }

        if ($this->option('pretend')) {
            foreach ($report->lines() as $line) {
                $this->line(OutputFormatter::escape($line));
            }

            $this->components->info('Pretend run: nothing was written.');
        }

        return $console->blocked() ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Whether the application already has users, whom the run leaves unable to sign in until the migrations ran.
     */
    private function hasUsers(Connection $connection): bool
    {
        return $connection->getSchemaBuilder()->hasTable(MigrateStep::USERS) && $connection->table(MigrateStep::USERS)->exists();
    }

    /**
     * Prints the message of an error that stops the run, and fails. Every PHP warning raised in a step reaches here as
     * an `ErrorException`, a programming error included, so with `-v` the file and line it was raised at follow. The
     * trace is not printed: its arguments can hold the content of a file the run writes. A database error is printed
     * as the preflight prints one, with the host, database, user and password of the connection masked.
     */
    private function failWith(Throwable $exception, Connection $connection): int
    {
        // A QueryException is a PDOException.
        $this->components->error($exception instanceof LostConnectionException || $exception instanceof PDOException
            ? InstallPreflight::maskedDriverMessage($exception, (array) $connection->getConfig())
            : $exception->getMessage());

        if ($this->output->isVerbose()) {
            $this->line(OutputFormatter::escape(sprintf('Raised at %s:%d (%s)', $exception->getFile(), $exception->getLine(), $exception::class)));
        }

        return self::FAILURE;
    }

    /**
     * Say which repositories to add when Composer cannot find a chosen module: the module is not on Packagist, and
     * Composer reads `repositories` only from the application's own `composer.json`. Lists every package of the
     * catalog that is not on disk, because the modules a chosen one requires are not known until it can be read.
     *
     * @throws JsonException when Core's `composer.json` cannot be read
     */
    private function failWithRepositories(PackageNotFound $exception, ModuleCatalog $catalog, ModuleRepositories $repositories, LocalPackages $local): int
    {
        $absent = array_values(array_filter(
            [ModuleCatalog::CORE, ...array_keys($catalog->optional())],
            static fn (string $package): bool => $package === $exception->package || $local->directory($package) === null,
        ));

        $this->components->error(sprintf("Composer cannot find %s. Laraplate's modules are not on Packagist yet: add their repositories, then run the install again:", $exception->package));

        foreach ($repositories->configCommands($absent) as $command) {
            $this->line($command);
        }

        return self::FAILURE;
    }

    /**
     * The steps that set Laraplate up once its packages are installed, in the order they run: on the `--continue`
     * path, in the same process when every package is already installed, and under `--pretend`, where they only plan.
     * On a real run the instructions a step records are printed after its `apply()`.
     *
     * The writes go in a safe order. The `User` model comes first: once the scan is on, Core refuses to register
     * with a model that does not extend its own. Then the configuration and the scan, the statuses file and, when it
     * exists, the modules table, then the caches, so that the child processes that list the routes and run the
     * migrations see the enabled modules. After the migrations the statuses go into the modules table they created.
     *
     * @param  list<string>  $packages
     * @param  list<string>  $missing  The packages a pretend run plans to `composer require` first, else none.
     * @return list<InstallStep>
     */
    private function steps(Application $app, ProcessRunner $runner, LocalPackages $local, ModuleCatalog $catalog, Repository $config, InstallConsole $console, array $packages, array $missing, Connection $connection): array
    {
        $basePath = $app->basePath();

        $applicationRoutes = new ApplicationRoutesStep($runner, $basePath);
        $statuses = new ModuleStatusesStep($console, $basePath, $local, $packages, $catalog, $missing);

        return [
            new UserModelStep($console, $basePath, new UserModelPatcher(), (bool) $this->option('patch-user')),
            $applicationRoutes,
            new ConfigurationStep($console, $basePath, $config),
            $statuses,
            new ModuleTableStep($console, $statuses, false),
            new ComposerScriptsStep($console, $basePath),
            new ClearCachesStep($console, $runner, $basePath),
            new RouteConflictsStep($console, $runner, $basePath, $applicationRoutes),
            new MigrateStep($console, $runner, $basePath, $connection, (bool) $this->option('migrate')),
            new ModuleTableStep($console, $statuses, true),
        ];
    }

    /**
     * The optional modules named by `--modules`, or chosen in the prompt, or none when the command is not interactive.
     *
     * @throws InvalidArgumentException
     *
     * @return list<string>
     */
    private function chooseModules(ModuleCatalog $catalog, PlatformFacts $facts): array
    {
        $named = $this->option('modules');

        if (is_string($named) && $named !== '') {
            return $this->requestedPackages($catalog);
        }

        if (! $this->input->isInteractive()) {
            return [];
        }

        $options = [];

        foreach ($catalog->optional() as $package => $description) {
            $options[$package] = $catalog->shortName($package) . ': ' . $description;
        }

        $chosen = multiselect(
            label: 'Which modules do you want to install? Core is always installed.',
            options: $options,
            default: array_values(array_filter(array_keys($options), $facts->isInstalled(...))),
            required: false,
        );

        return array_values(array_map(strval(...), $chosen));
    }

    /**
     * The packages named by `--modules`, resolved to full names, Core first. Without the option only Core.
     *
     * @throws InvalidArgumentException
     *
     * @return list<string>
     */
    private function requestedPackages(ModuleCatalog $catalog): array
    {
        $named = $this->option('modules');
        $packages = [ModuleCatalog::CORE];

        foreach (is_string($named) ? explode(',', $named) : [] as $name) {
            if (mb_trim($name) !== '') {
                $packages[] = $catalog->resolve($name);
            }
        }

        return array_values(array_unique($packages));
    }

    /**
     * Core, the chosen modules in the order given, then every module they require, directly or not. Each added
     * module is announced with the chosen modules that pulled it in and, when it came through other modules, the
     * chain: `required by getlaraplate/larames through getlaraplate/laraerp`. A chain that passes through another
     * chosen module is left to that module: with `mes,erp`, CRM is required by `getlaraplate/laraerp` alone.
     *
     * Only the modules of the catalog may be pulled in: every name goes to `composer require` and then to the
     * `--continue` process, which accepts nothing else. Another `getlaraplate/*` requirement stops the run first.
     *
     * @param  list<string>  $chosen
     *
     * @throws InvalidArgumentException when a module requires a `getlaraplate/*` package the catalog does not offer
     * @throws JsonException when Core's `composer.json` cannot be read
     * @throws RuntimeException when Composer cannot describe a package
     *
     * @return list<string>
     */
    private function resolveWithRequirements(ModuleDependencies $dependencies, ModuleCatalog $catalog, array $chosen): array
    {
        $chosen = array_values(array_unique(array_filter($chosen, static fn (string $package): bool => $package !== ModuleCatalog::CORE)));
        $direct = [];
        $pulledBy = [];

        foreach ($chosen as $root) {
            $queue = [$root];
            $through = [$root => []];

            while ($queue !== []) {
                $package = array_shift($queue);
                $direct[$package] ??= array_values(array_filter($dependencies->requires($package), static fn (string $name): bool => $name !== ModuleCatalog::CORE));

                foreach ($direct[$package] as $required) {
                    if (array_key_exists($required, $through)) {
                        continue;
                    }

                    $this->assertModule($catalog, $required, $package);
                    $through[$required] = $package === $root ? [] : [...$through[$package], $package];

                    // Another chosen module walks its own requirements and names what it pulls in, so a chain never
                    // passes through it.
                    if (in_array($required, $chosen, true)) {
                        continue;
                    }

                    $queue[] = $required;
                    $pulledBy[$required][] = implode(' through ', [$root, ...$through[$required]]);
                }
            }
        }

        foreach ($pulledBy as $package => $chains) {
            $this->components->info(sprintf('Adding %s: required by %s.', $package, implode(', ', $chains)));
        }

        return [ModuleCatalog::CORE, ...$chosen, ...array_keys($pulledBy)];
    }

    /**
     * Refuse a required `getlaraplate/*` package that is not a module of the catalog, naming the module that requires it.
     *
     * @throws InvalidArgumentException
     * @throws JsonException when Core's `composer.json` cannot be read
     */
    private function assertModule(ModuleCatalog $catalog, string $package, string $requiredBy): void
    {
        try {
            $catalog->resolve($package);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException(sprintf(
                '%s requires %s, which is not a module this version of %s offers (%s). Nothing was installed.',
                $requiredBy,
                $package,
                ModuleCatalog::CORE,
                implode(', ', array_keys($catalog->optional())),
            ));
        }
    }

    /**
     * Print the composer command, ask when interactive, run it and then continue in a fresh PHP process.
     * Returns the exit code to stop with: the run never goes on in this process, whose autoloader is stale.
     *
     * @param  list<string>  $packages
     * @param  list<string>  $missing
     */
    private function requirePackages(ProcessRunner $runner, PlatformFacts $facts, Application $app, array $packages, array $missing): int
    {
        $command = ['composer', 'require', ...$missing];
        $this->line('  ' . implode(' ', $command));

        if ($this->input->isInteractive() && ! confirm('Run this command now?', default: true)) {
            $this->components->info('Nothing was installed. Run the command above, then: ' . implode(' ', $this->continueCommand($packages, false, '<fg=default>php artisan</>')));

            return self::SUCCESS;
        }

        $stream = function (string $chunk): void {
            $this->output->write($chunk);
        };
        $result = $runner->run($command, $app->basePath(), $stream);

        if (! $result->successful()) {
            // The output, stderr included, was streamed as it came: printing it again would show it twice.
            $this->components->error(sprintf('composer require failed with exit code %d. Its output is above.', $result->exitCode));

            return self::FAILURE;
        }

        $tty = $this->childHasTerminal($facts);

        if ($this->input->isInteractive() && ! $tty) {
            $this->components->warn('This terminal cannot be shared with a child process: the remaining steps run non-interactively and will print what they would change instead of asking.');
        }

        return $runner->run([PHP_BINARY, $app->basePath('artisan'), ...$this->continueCommand($packages, ! $tty)], $app->basePath(), $stream, $tty)->exitCode;
    }

    /**
     * Under pretend: the composer command and the fresh process that would follow it, printed with the report.
     *
     * @param  list<string>  $packages
     * @param  list<string>  $missing
     */
    private function planRequire(InstallReport $report, PlatformFacts $facts, Application $app, array $packages, array $missing): void
    {
        if ($missing === []) {
            $report->instruct('Every chosen package is already installed.');

            return;
        }

        $report->instruct(implode(' ', ['composer', 'require', ...$missing]));
        $report->instruct('then, in a fresh PHP process: ' . implode(' ', [PHP_BINARY, $app->basePath('artisan'), ...$this->continueCommand($packages, ! $this->childHasTerminal($facts))]));
    }

    /**
     * The artisan arguments of the fresh process: the full resolved list and the options that matter later.
     *
     * @param  list<string>  $packages
     * @return list<string>
     */
    private function continueCommand(array $packages, bool $noInteraction, string $artisan = ''): array
    {
        $arguments = ['laraplate:install', '--continue', '--modules=' . implode(',', $packages)];

        foreach (['migrate', 'patch-user'] as $option) {
            if ($this->option($option)) {
                $arguments[] = '--' . $option;
            }
        }

        if ($noInteraction) {
            $arguments[] = '--no-interaction';
        }

        return $artisan === '' ? $arguments : [$artisan, ...$arguments];
    }

    /**
     * Whether the fresh process can be given the terminal: only when this run is interactive and the platform allows it.
     */
    private function childHasTerminal(PlatformFacts $facts): bool
    {
        return $this->input->isInteractive() && $facts->ttySupported();
    }
}
