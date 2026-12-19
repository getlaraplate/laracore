<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use InvalidArgumentException;
use Laraplate\Core\Database\Copy\CopyOptions;
use Laraplate\Core\Database\Copy\DatabaseCopier;
use Laraplate\Core\Overrides\Command;
use Override;
use RuntimeException;

/**
 * Rebuild a target connection with the migrations and copy into it every table of the default connection.
 */
final class DatabaseCopyCommand extends Command
{
    #[Override]
    protected $signature = 'db:copy
        {target : Name of a connection in config/database.php to rebuild and fill}
        {--source= : Connection to read from (default: the default connection)}
        {--set=* : Replace a key of the target connection, as key=value (host=127.0.0.1)}
        {--only=* : Copy only these tables}
        {--except=* : Do not copy these tables, on top of core.db_copy.skip_tables}
        {--chunk= : Rows read and written per chunk}
        {--no-migrate : Do not migrate the source (migrate) and the target (migrate:fresh) first}
        {--force : Allow a target whose host is not local}';

    #[Override]
    protected $description = 'Rebuild a connection with the migrations and copy the default connection into it <fg=green>(⚡ Laraplate\Core)</fg=green>';

    public function handle(DatabaseCopier $copier): int
    {
        $source_option = $this->option('source');
        $default = config('database.default');
        $source = is_string($source_option) && $source_option !== '' ? $source_option : (is_string($default) ? $default : '');
        $target = $this->argument('target');

        try {
            $report = $copier->copy($source, $target, $this->copyOptions(), fn (string $table): null => $this->line('  copying ' . $table));
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $rows = [];

        foreach ($report->tables as $table => $counts) {
            $rows[] = [$table, $counts['source'], $counts['target'], $counts['error'] ?? ($counts['source'] === $counts['target'] ? 'ok' : 'COUNT DIFFERS')];
        }

        $this->table(['Table', 'Source', 'Target', 'Result'], $rows);

        if ($report->missing !== []) {
            $this->components->warn('Not on the target, not copied: ' . implode(', ', $report->missing));
        }

        foreach ($report->constraint_errors as $constraint_error) {
            $this->components->error($constraint_error);
        }

        if (! $report->isSuccessful()) {
            $this->components->error('Copy incomplete: ' . implode(', ', $report->failedTables()));

            return self::FAILURE;
        }

        $this->components->info(count($report->tables) . ' table(s) copied from [' . $source . '] to [' . $target . '].');

        return self::SUCCESS;
    }

    private function copyOptions(): CopyOptions
    {
        $chunk = $this->option('chunk');

        return new CopyOptions(
            only: $this->listOption('only'),
            except: $this->listOption('except'),
            chunk: is_numeric($chunk) && (int) $chunk > 0 ? (int) $chunk : $this->configuredChunk(),
            migrate: ! $this->option('no-migrate'),
            force: (bool) $this->option('force'),
            overrides: $this->overrides(),
        );
    }

    private function configuredChunk(): int
    {
        $chunk = config('core.db_copy.chunk', 1000);

        return is_int($chunk) && $chunk > 0 ? $chunk : 1000;
    }

    /**
     * @return list<string>
     */
    private function listOption(string $name): array
    {
        $values = $this->option($name);

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    /**
     * @return array<string, string>
     */
    private function overrides(): array
    {
        $overrides = [];

        foreach ($this->listOption('set') as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $overrides[$key] = $value;
        }

        return $overrides;
    }
}
