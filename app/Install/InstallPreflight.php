<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Database\Schema\Builder;
use Laraplate\Core\Database\UsersTableColumns;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Throwable;

/**
 * Refuses an application Laraplate cannot run in, before anything is written.
 */
final readonly class InstallPreflight
{
    /**
     * The lowest PHP version Laraplate runs on.
     */
    public const string MINIMUM_PHP = '8.5.0';

    /**
     * The Laravel major version Laraplate runs on.
     */
    public const int LARAVEL_MAJOR = 13;

    /**
     * The PHP extensions Core needs.
     *
     * @var list<string>
     */
    public const array EXTENSIONS = ['pcntl', 'posix', 'redis', 'sockets', 'intl'];

    /**
     * The starter kits that ship their own authentication and clash with Fortify.
     *
     * @var list<string>
     */
    public const array STARTER_KITS = ['laravel/breeze', 'laravel/jetstream'];

    public function __construct(
        private PlatformFacts $facts,
        private Builder $schema,
        private string $basePath,
    ) {}

    /**
     * Whether a column descriptor from `Schema::getColumns()` is what `$table->id()` produces on the driver:
     * an auto-incrementing big integer, unsigned where the engine has that notion.
     *
     * @param  array{name?: string, type_name?: string, type?: string, collation?: string|null, nullable?: bool, default?: mixed, auto_increment?: bool, comment?: string|null, generation?: array{type: string, expression: string|null}|null}  $column
     * @param  bool  $primary  Whether the column is the whole primary key of the table.
     */
    public static function isIdentityKey(array $column, string $driver, bool $primary = true): bool
    {
        $typeName = mb_strtolower($column['type_name'] ?? '');
        $type = mb_strtolower($column['type'] ?? '');
        $autoIncrement = $column['auto_increment'] ?? false;

        return match ($driver) {
            // `bigIncrements` is `integer primary key autoincrement`: SQLite integers hold 64 bits.
            'sqlite' => $typeName === 'integer' && $autoIncrement,
            // `bigint unsigned auto_increment`; `type` is the full `column_type`, `bigint(20) unsigned` on old servers.
            'mysql', 'mariadb' => $typeName === 'bigint' && preg_match('/^bigint(\(\d+\))? unsigned/', $type) === 1 && $autoIncrement,
            // `bigserial` has a `nextval` default, which the processor reports as auto-increment. An identity
            // column has no default and cannot be told apart by `getColumns()`: a non-null big integer that is
            // the whole primary key is accepted.
            'pgsql' => in_array($typeName, ['int8', 'bigint'], true)
                && ($autoIncrement || ($primary && ! ($column['nullable'] ?? true) && ($column['default'] ?? null) === null)),
            // `bigint identity(1,1)`: `is_identity` is reported as auto-increment.
            'sqlsrv' => $typeName === 'bigint' && $autoIncrement,
            default => in_array($typeName, ['bigint', 'int8', 'integer'], true) && $autoIncrement,
        };
    }

    /**
     * Check the application and return the reasons it is refused. An empty list means it passes.
     *
     * @return list<string>
     */
    public function check(): array
    {
        return [
            ...$this->checkVersions(),
            ...$this->checkExtensions(),
            ...$this->checkStarterKits(),
            ...$this->checkUsersTable(),
        ];
    }

    /**
     * @return list<string>
     */
    private function checkVersions(): array
    {
        $reasons = [];

        if (version_compare($this->facts->phpVersion(), self::MINIMUM_PHP, '<')) {
            $reasons[] = sprintf('PHP %s or newer is required, this is PHP %s.', self::MINIMUM_PHP, $this->facts->phpVersion());
        }

        if ((int) explode('.', $this->facts->laravelVersion())[0] !== self::LARAVEL_MAJOR) {
            $reasons[] = sprintf('Laravel ^%d is required, this is Laravel %s.', self::LARAVEL_MAJOR, $this->facts->laravelVersion());
        }

        return $reasons;
    }

    /**
     * @return list<string>
     */
    private function checkExtensions(): array
    {
        $loaded = array_map(strtolower(...), $this->facts->loadedExtensions());
        $reasons = [];

        foreach (self::EXTENSIONS as $extension) {
            if (! in_array($extension, $loaded, true)) {
                $reasons[] = sprintf('The PHP extension "%s" is required and is not loaded.', $extension);
            }
        }

        return $reasons;
    }

    /**
     * @return list<string>
     */
    private function checkStarterKits(): array
    {
        $reasons = [];

        foreach (self::STARTER_KITS as $package) {
            if ($this->facts->isInstalled($package)) {
                $reasons[] = sprintf('%s is installed. Laraplate brings its own authentication (Fortify) and cannot run beside it.', $package);
            }
        }

        return $reasons;
    }

    /**
     * @return list<string>
     */
    private function checkUsersTable(): array
    {
        try {
            return $this->inspectUsersTable();
        } catch (Throwable) {
            $connection = $this->schema->getConnection();

            return [sprintf(
                'The database connection "%s" (%s) could not be reached, so the "users" table was not checked.',
                (string) $connection->getName(),
                $connection->getDriverName(),
            )];
        }
    }

    /**
     * @return list<string>
     */
    private function inspectUsersTable(): array
    {
        if (! $this->schema->hasTable('users')) {
            return $this->hasUsersMigration() ? [] : ['There is no "users" table and no migration in database/migrations creates it.'];
        }

        $column = null;

        foreach ($this->schema->getColumns('users') as $candidate) {
            if ($candidate['name'] === 'id') {
                $column = $candidate;

                break;
            }
        }

        if ($column === null) {
            return ['The "users" table has no "id" column.'];
        }

        $driver = $this->schema->getConnection()->getDriverName();
        $reasons = [];

        if (! self::isIdentityKey($column, $driver, $this->isOnlyPrimaryKey())) {
            $reasons[] = sprintf(
                'The "users.id" column is "%s". Laraplate needs an auto-incrementing unsigned big integer, as $table->id() creates; UUID and ULID keys are not supported.',
                $column['type'],
            );
        }

        return [...$reasons, ...UsersTableColumns::conflicts($this->schema, 'users')];
    }

    private function isOnlyPrimaryKey(): bool
    {
        foreach ($this->schema->getIndexes('users') as $index) {
            if ($index['primary'] && $index['columns'] === ['id']) {
                return true;
            }
        }

        return false;
    }

    /**
     * A users migration is a file whose name holds `create_users_table` or whose body creates the `users` table.
     */
    private function hasUsersMigration(): bool
    {
        $files = glob($this->basePath . '/database/migrations/*.php');

        foreach ($files === false ? [] : $files as $file) {
            if (str_contains(basename($file), 'create_users_table')) {
                return true;
            }

            if (preg_match('/Schema::create\(\s*[\'"]users[\'"]/', (string) file_get_contents($file)) === 1) {
                return true;
            }
        }

        return false;
    }
}
