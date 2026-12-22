<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Console;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionResolverInterface;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\InstallPreflight;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Overrides\Command;
use Override;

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
        {--migrate : Run the migrations}
        {--patch-user : Add the Laraplate columns to the existing users table}
        {--continue : Resume an interrupted installation}';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Set up Laraplate in this application <fg=green>(⚡ Laraplate\Core)</fg=green>';

    /**
     * Execute the console command.
     */
    public function handle(Application $app, PlatformFacts $facts, ConnectionResolverInterface $connections): int
    {
        $reasons = new InstallPreflight($facts, $connections->connection()->getSchemaBuilder(), $app->basePath())->check();

        if ($reasons !== []) {
            foreach ($reasons as $reason) {
                $this->components->error($reason);
            }

            return self::FAILURE;
        }

        $report = new InstallReport();

        if ($this->option('pretend')) {
            foreach ($report->lines() as $line) {
                $this->line($line);
            }

            $this->components->info('Pretend run: nothing was written.');
        }

        return self::SUCCESS;
    }
}
