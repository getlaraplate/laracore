<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Database\LostConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Builder;
use Laraplate\Core\Database\UsersTableColumns;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use PDOException;
use Yajra\Oci8\Oci8Connection;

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

    /**
     * @param  string  $basePath  The application root, which the reasons name paths relative to.
     * @param  string|null  $migrationsPath  The application's migrations directory, `database/migrations` under `$basePath` by default.
     */
    public function __construct(
        private PlatformFacts $facts,
        private Builder $schema,
        private string $basePath,
        private ?string $migrationsPath = null,
    ) {}

    /**
     * Whether a column descriptor from `Schema::getColumns()` is what `$table->id()` produces on the driver:
     * an auto-incrementing big integer, unsigned where the engine has that notion.
     *
     * @param  array{name?: string, type_name?: string, type?: string, collation?: string|null, nullable?: bool, default?: mixed, auto_increment?: bool, comment?: string|null, generation?: array{type: string, expression: string|null}|null}  $column
     * @param  bool  $sequence  On pgsql, whether `pg_get_serial_sequence()` names a sequence behind the column; on
     *                          oracle, whether the key sequence yajra/laravel-oci8 creates for it exists.
     */
    public static function isIdentityKey(array $column, string $driver, bool $sequence = false): bool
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
            // column has no default, so `getColumns()` cannot tell it from a manually assigned key: the sequence
            // that both own decides.
            'pgsql' => in_array($typeName, ['int8', 'bigint'], true) && ($autoIncrement || $sequence),
            // `bigint identity(1,1)`: `is_identity` is reported as auto-increment.
            'sqlsrv' => $typeName === 'bigint' && $autoIncrement,
            // `number(19,0)`, reported as `bigint`. Below `server_version` 12c the processor reports no auto-increment:
            // yajra/laravel-oci8 feeds the key from a sequence through a trigger, so the sequence decides.
            'oracle' => $type === 'bigint' && ($autoIncrement || $sequence),
            default => in_array($typeName, ['bigint', 'int8', 'integer'], true) && $autoIncrement,
        };
    }

    /**
     * The message of the driver on one line, without the connection details Laravel appends to a query exception
     * and without any host, database, user name or password of the connection's configuration the driver repeats.
     *
     * A password or URL is masked wherever it stands, however short. A host, database or user name is masked only
     * where it stands alone, not inside a longer name: a database `a` or a host `db` leaves `db.internal` and the
     * rest of the words alone.
     *
     * @param  array<array-key, mixed>  $config  The configuration of the connection the exception came from.
     */
    public static function maskedDriverMessage(LostConnectionException|PDOException|QueryException $exception, array $config): string
    {
        $message = $exception instanceof QueryException && $exception->getPrevious() !== null
            ? $exception->getPrevious()->getMessage()
            : $exception->getMessage();

        /** @var list<array{value: string, anywhere: bool}> $values */
        $values = [];

        foreach (['host' => false, 'database' => false, 'username' => false, 'password' => true, 'url' => true] as $key => $anywhere) {
            foreach ((array) ($config[$key] ?? []) as $value) {
                if ((is_string($value) || is_int($value)) && (string) $value !== '') {
                    $values[] = ['value' => (string) $value, 'anywhere' => $anywhere];
                }
            }
        }

        usort($values, static fn (array $a, array $b): int => mb_strlen($b['value']) <=> mb_strlen($a['value']));

        foreach ($values as $value) {
            // A message that is not valid UTF-8 cannot be matched by word: it is masked wherever the value stands.
            $alone = $value['anywhere']
                ? null
                : preg_replace('/(?<![\p{L}\p{N}_.-])' . preg_quote($value['value'], '/') . '(?![\p{L}\p{N}_-]|\.[\p{L}\p{N}_-])/u', '***', $message);
            $message = $alone ?? str_replace($value['value'], '***', $message);
        }

        return mb_trim((string) preg_replace('/\s+/', ' ', $message));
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
        } catch (LostConnectionException|PDOException|QueryException $exception) {
            $connection = $this->schema->getConnection();

            return [sprintf(
                'The database connection "%s" (%s) could not be reached, so the "users" table was not checked: %s',
                (string) $connection->getName(),
                $connection->getDriverName(),
                self::maskedDriverMessage($exception, (array) $connection->getConfig()),
            )];
        }
    }

    /**
     * @return list<string>
     */
    private function inspectUsersTable(): array
    {
        if (! $this->schema->hasTable('users')) {
            return $this->hasUsersMigration() ? [] : [sprintf('There is no "users" table and no migration in %s creates it.', $this->relativeMigrationsPath())];
        }

        $column = null;
        $hasName = false;

        foreach ($this->schema->getColumns('users') as $candidate) {
            if ($candidate['name'] === 'id') {
                $column = $candidate;
            }

            $hasName = $hasName || $candidate['name'] === 'name';
        }

        if ($column === null) {
            return ['The "users" table has no "id" column.'];
        }

        $driver = $this->schema->getConnection()->getDriverName();
        $reasons = [];

        if (! $hasName) {
            $reasons[] = 'The "users" table has no "name" column. Laraplate derives each username from it, and its User model uses it.';
        }

        $shared = $this->sharedUsernames();

        if ($shared > 0) {
            $reasons[] = sprintf(
                'The "users.username" column holds %d %s that several rows share, as the database compares them (an empty string included). Laraplate makes the username unique: give each row its own username, or set the duplicates to null so that the migration derives them from the name.',
                $shared,
                $shared === 1 ? 'value' : 'values',
            );
        }

        $sequence = match ($driver) {
            'pgsql' => $this->hasSerialSequence(),
            'oracle' => $this->hasOracleKeySequence(),
            default => false,
        };

        if (! self::isIdentityKey($column, $driver, $sequence)) {
            $reasons[] = sprintf(
                'The "users.id" column is "%s". Laraplate needs an auto-incrementing unsigned big integer, as $table->id() creates; UUID and ULID keys are not supported.',
                $column['type'],
            );
        }

        return [...$reasons, ...UsersTableColumns::conflicts($this->schema, 'users')];
    }

    /**
     * How many values of an application's own `users.username` column several rows share, grouped by the database
     * with the column's collation, as the unique index the migration adds compares them: on MySQL a `_ci` collation
     * groups `Ada` with `ada`. Nothing to check once the index exists, or when the engine cannot group the column (a
     * CLOB on Oracle): the migration then reports a duplicate itself.
     */
    private function sharedUsernames(): int
    {
        if (! $this->schema->hasColumn('users', 'username') || $this->schema->hasIndex('users', 'users_username_UN')) {
            return 0;
        }

        try {
            $connection = $this->schema->getConnection();

            return $connection->query()->fromSub(
                $connection->table('users')->select('username')->whereNotNull('username')->groupBy('username')->havingRaw('count(*) > 1'),
                'shared_usernames',
            )->count();
        } catch (QueryException) {
            return 0;
        }
    }

    /**
     * On pgsql, whether a sequence feeds `users.id`: `pg_get_serial_sequence()` names one for `bigserial` and for an
     * identity column alike, and none for a key the application assigns itself.
     */
    private function hasSerialSequence(): bool
    {
        $connection = $this->schema->getConnection();
        $row = $connection->selectOne("select pg_get_serial_sequence(?, 'id') as sequence", [$connection->getTablePrefix() . 'users']);

        return is_object($row) && isset($row->sequence) && is_string($row->sequence) && $row->sequence !== '';
    }

    /**
     * On oracle, whether the sequence yajra/laravel-oci8 creates for an auto-incrementing `users.id` exists. It names
     * it `users_id_seq`, cut to the connection's `max_name_len` less the table prefix, and prefixes it like a table.
     */
    private function hasOracleKeySequence(): bool
    {
        $connection = $this->schema->getConnection();

        if (! $connection instanceof Oci8Connection) {
            return false;
        }

        $prefix = $connection->getTablePrefix();

        return $connection->getSequence()->exists($prefix . mb_substr('users_id_seq', 0, $connection->getMaxLength() - mb_strlen($prefix)));
    }

    /**
     * The migrations directory as the reasons name it: relative to the application when it lies inside it.
     */
    private function relativeMigrationsPath(): string
    {
        $path = mb_rtrim($this->migrationsPath(), '/');

        return str_starts_with($path, $this->basePath . '/') ? mb_substr($path, mb_strlen($this->basePath) + 1) : $path;
    }

    /**
     * The migrations directory of the application, absolute.
     */
    private function migrationsPath(): string
    {
        return $this->migrationsPath ?? $this->basePath . '/database/migrations';
    }

    /**
     * A users migration is a file whose name holds `create_users_table` or whose body creates the `users` table,
     * on the default connection or on a named one.
     */
    private function hasUsersMigration(): bool
    {
        $files = glob($this->migrationsPath() . '/*.php');

        foreach ($files === false ? [] : $files as $file) {
            if (str_contains(basename($file), 'create_users_table')) {
                return true;
            }

            if (preg_match('/Schema::(?:connection\((?:[^()]|\([^()]*\))*\)\s*->\s*)?create\(\s*[\'"]users[\'"]/', (string) file_get_contents($file)) === 1) {
                return true;
            }
        }

        return false;
    }
}
