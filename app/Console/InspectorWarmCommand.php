<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Inspector\SchemaInspector;
use Laraplate\Core\Overrides\Command;
use Override;
use Symfony\Component\Console\Command\Command as BaseCommand;

final class InspectorWarmCommand extends Command
{
    #[Override]
    protected $signature = 'inspector:warm
                            {tables?* : Optional table names to warm. If none given, all tables on the connection are warmed.}
                            {--connection= : Database connection name.}';

    #[Override]
    protected $description = 'Warm the schema inspector cache for the given tables (or all tables) <fg=green>(⚡ Laraplate\Core)</fg=green>';

    public function handle(): int
    {
        $connection = $this->option('connection');
        $tables = $this->argument('tables');

        if ($tables === [] || $tables === null) {
            /** @phpstan-ignore staticMethod.notFound */
            $list = Schema::connection($connection)->getTables();
            $tables = array_column($list, 'name');
        }

        if ($tables === []) {
            $this->info('No tables to warm.');

            return BaseCommand::SUCCESS;
        }

        $inspector = SchemaInspector::getInstance();
        $warmed = 0;

        foreach ($tables as $table) {
            $inspected = $inspector->table((string) $table, $connection);

            if ($inspected instanceof \Laraplate\Core\Inspector\Entities\Table) {
                $warmed++;
            }
        }

        $this->info(sprintf('Warmed inspector cache for %d table(s).', $warmed));

        return BaseCommand::SUCCESS;
    }
}
