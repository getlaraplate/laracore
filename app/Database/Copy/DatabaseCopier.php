<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Copy;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Laraplate\Core\Support\Db2Drivers;
use RuntimeException;
use Throwable;

/**
 * Rebuilds a target connection with the migrations and copies into it the rows of a source connection.
 *
 * Unless told otherwise it first runs the pending migrations of the source too, so both sides are at the same version.
 *
 * The tables it copies are emptied first: what the migrations seeded is replaced by the source's rows.
 */
final readonly class DatabaseCopier
{
    private const array LOCAL_HOSTS = ['', '127.0.0.1', 'localhost', '::1'];

    public function __construct(private DatabaseManager $db, private Kernel $artisan) {}

    /**
     * @param  (callable(string): mixed)|null  $progress  Called with the name of each table before it is copied.
     */
    public function copy(string $source_name, string $target_name, CopyOptions $options, ?callable $progress = null): CopyReport
    {
        $target_config = $this->targetConfiguration($target_name, $options->overrides);
        $source_config = $this->connectionConfiguration($source_name);

        $this->assertCopyable($source_name, $source_config, $target_name, $target_config, $options->force);

        // The target keeps its own name: drivers such as Db2's are registered per connection name when the
        // application boots, so a connection created now under a new name would have none.
        $original = config('database.connections.' . $target_name);
        // The same connection may be both: another database on the same server. The source then keeps its own
        // configuration under a second name for the run.
        $source_connection = $source_name === $target_name ? $source_name . '__copy_source' : $source_name;

        if ($source_connection !== $source_name) {
            Config::set('database.connections.' . $source_connection, $source_config);
            $this->db->purge($source_connection);
        }

        Config::set('database.connections.' . $target_name, $target_config);
        $this->db->purge($target_name);

        try {
            if ($options->migrate) {
                // Both sides are brought to the version of the code, so the schemas the rows move between are the same.
                // The source only gets its pending migrations, never a fresh start: its rows are what is copied.
                $this->migrate($source_connection, false);
                $this->migrate($target_name, true);
            }

            return $this->copyTables($this->db->connection($source_connection), $this->db->connection($target_name), $options, $progress);
        } finally {
            Config::set('database.connections.' . $target_name, $original);
            $this->db->purge($target_name);

            if ($source_connection !== $source_name) {
                Config::set('database.connections.' . $source_connection, null);
                $this->db->purge($source_connection);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $source_config
     * @param  array<string, mixed>  $target_config
     */
    public function assertCopyable(string $source_name, array $source_config, string $target_name, array $target_config, bool $force): void
    {
        if ($this->identity($source_config) === $this->identity($target_config)) {
            throw new InvalidArgumentException('The target is the same database as the source: nothing would be left to copy from.');
        }

        if (! $force && ! $this->isLocal($target_config)) {
            throw new InvalidArgumentException(
                'The target host is not local and migrate:fresh would drop every table in it. Pass --force to copy anyway.',
            );
        }
    }

    private function migrate(string $connection, bool $fresh): void
    {
        $command = $fresh ? 'migrate:fresh' : 'migrate';
        $exit_code = $this->artisan->call($command, ['--database' => $connection, '--force' => true]);

        if ($exit_code !== 0) {
            throw new RuntimeException($command . ' failed on the ' . ($fresh ? 'target' : 'source') . ': ' . mb_trim($this->artisan->output()));
        }
    }

    private function copyTables(Connection $source, Connection $target, CopyOptions $options, ?callable $progress): CopyReport
    {
        $source_tables = $this->tableNames($source);
        $target_tables = $this->tableNames($target);
        $target_by_lower = [];

        foreach ($target_tables as $table) {
            $target_by_lower[mb_strtolower($table)] = $table;
        }

        $configured = array_values(array_filter((array) config('core.db_copy.skip_tables', []), is_string(...)));
        $skip = array_map(static fn (string $table): string => mb_strtolower($table), [...$configured, ...$options->except]);
        $only = array_map(static fn (string $table): string => mb_strtolower($table), $options->only);
        $missing = [];
        $tables = [];

        foreach ($source_tables as $table) {
            $lower = mb_strtolower($table);

            if (in_array($lower, $skip, true) || ($only !== [] && ! in_array($lower, $only, true))) {
                continue;
            }

            if (! isset($target_by_lower[$lower])) {
                $missing[] = $table;

                continue;
            }

            $tables[$table] = $target_by_lower[$lower];
        }

        $order = TableOrder::sort($target->getSchemaBuilder(), array_values($tables));
        $family = Db2Drivers::family($target->getDriverName());

        $deferrable = LoadMode::supports($family);
        $load = new LoadMode($target, $family);
        $constraint_errors = [];

        if ($order['cyclic'] !== [] && ! $deferrable) {
            throw new RuntimeException(
                'These tables reference each other and ' . $family . ' cannot defer foreign keys: ' . implode(', ', $order['cyclic']),
            );
        }

        $copier = new TableCopier($source, $target, new ValueConverter($family), $options->chunk);
        $sequences = new SequenceSync($target, $family);
        $source_names = array_flip($tables);
        $report = [];

        if ($deferrable) {
            $load->begin();
        }

        try {
            // migrate:fresh leaves the rows its own migrations seed; the copy replaces them, children first.
            foreach (array_reverse([...$order['ordered'], ...$order['cyclic']]) as $table) {
                $target->table($table)->delete();
            }

            foreach ([...$order['ordered'], ...$order['cyclic']] as $table) {
                $source_table = $source_names[$table];

                if ($progress !== null) {
                    $progress($table);
                }

                $report[$table] = $this->copyTable($copier, $sequences, $source, $target, $source_table, $table);
            }
        } finally {
            if ($deferrable) {
                $constraint_errors = $load->end();
            }
        }

        return new CopyReport($report, $missing, $constraint_errors);
    }

    /**
     * @return array{source: int, target: int, error: string|null}
     */
    private function copyTable(TableCopier $copier, SequenceSync $sequences, Connection $source, Connection $target, string $source_table, string $table): array
    {
        $error = null;

        try {
            $copier->copy($table);
            $sequences->sync($table);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        return [
            'source' => $source->table($source_table)->count(),
            'target' => $target->table($table)->count(),
            'error' => $error,
        ];
    }

    /**
     * @return list<string>
     */
    private function tableNames(Connection $connection): array
    {
        return $connection->getSchemaBuilder()->getTableListing(null, false);
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, mixed>
     */
    private function targetConfiguration(string $name, array $overrides): array
    {
        $config = $this->connectionConfiguration($name);

        foreach ($overrides as $key => $value) {
            $config[$key] = ctype_digit($value) && $key === 'port' ? (int) $value : $value;
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionConfiguration(string $name): array
    {
        $config = config('database.connections.' . $name);

        if (! is_array($config)) {
            throw new InvalidArgumentException("The database connection [{$name}] is not defined in config/database.php.");
        }

        /** @var array<string, mixed> $config */
        return $config;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function isLocal(array $config): bool
    {
        if (($config['driver'] ?? null) === 'sqlite') {
            return true;
        }

        $host = $config['host'] ?? '';

        if (! is_string($host)) {
            return false;
        }

        return in_array(mb_strtolower($host), self::LOCAL_HOSTS, true) || str_ends_with(mb_strtolower($host), '.localhost');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function identity(array $config): string
    {
        return implode('|', array_map(
            static fn (string $key): string => is_scalar($config[$key] ?? null) ? (string) $config[$key] : '',
            ['driver', 'host', 'port', 'database', 'service_name'],
        ));
    }
}
