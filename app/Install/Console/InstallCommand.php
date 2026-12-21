<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Console;

use Illuminate\Console\Command;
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
    public function handle(): int
    {
        return self::SUCCESS;
    }
}
