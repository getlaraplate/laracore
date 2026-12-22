<?php

declare(strict_types=1);

namespace Laraplate\Core\Helpers;

use Carbon\CarbonInterface;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laraplate\Core\Database\InsertIfMissing;
use Laraplate\Core\Events\ModuleActivatorFellBack;
use Laraplate\Core\Models\Module as ModuleRecord;
use LogicException;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\FileRepository;
use Nwidart\Modules\Module;
use Override;
use ReflectionClass;
use Throwable;

final class ModuleDatabaseActivator implements ActivatorInterface
{
    /**
     * The container binding that records that the application already reported a failed check of the modules table.
     */
    private const string FALLBACK_REPORTED_BINDING = 'laraplate.modules.activator-fell-back';

    /**
     * A DSN pair whose key ends in `password` or `pwd`, with its value: braced the ODBC way (`}}` is a `}`), quoted,
     * or bare up to a `;` or a blank. An open brace or quote runs to the end of the message.
     */
    private const string DSN_PASSWORD_PATTERN = <<<'REGEX'
        ~(password|pwd)[ \t]*=[ \t]*(?:\{(?:[^}]|\}\})*+(?:\}|$)|'(?:[^'\\]|\\.|'')*+(?:'|$)|"(?:[^"\\]|\\.|"")*+(?:"|$)|[^;\s]*)~i
        REGEX;

    /**
     * The scheme of a URL and its user information: everything up to the last `@` on the line before the next URL.
     */
    private const string URL_USER_INFORMATION_PATTERN = <<<'REGEX'
        ~(?<![a-z0-9+.-])([a-z][a-z0-9+.-]*://)(?:(?![a-z][a-z0-9+.-]*://)[^\r\n])*@~i
        REGEX;

    /**
     * @var class-string<Model>
     */
    public static string $MODEL_NAME = ModuleRecord::class;

    private readonly string $cacheKey;

    private readonly int $cacheLifetime;

    private readonly Repository $configs;

    /**
     * @var array<int, string>
     */
    private array $modulesStatuses;

    public function __construct(Container $app)
    {
        $this->configs = $app->make(Repository::class);
        $this->cacheKey = self::cacheKey();
        $lifetime = $this->config('cache-lifetime', 3600);
        $this->cacheLifetime = is_numeric($lifetime) ? (int) $lifetime : 3600;
        $this->modulesStatuses = $this->getModulesStatuses();
    }

    /**
     * Checks whether the modules table exists so the database activator can be used.
     * Uses only the DatabaseManager (Schema) so it works before Eloquent's connection
     * resolver is set. The module rows are created on first read by syncModules().
     *
     * A database or cache error makes it return false, so the multi activator falls back to the statuses file and
     * the boot goes on. The fallback is reported once per process: see reportFallback().
     */
    public static function checkModulesTable(): bool
    {
        try {
            $cache_key = 'modules_db_activator_checked';

            if (! app()->bound('db')) {
                return false;
            }

            // Cached "table exists" can be stale after migrate:fresh / drop-all; always verify.
            [$modules_table, $connection] = self::modulesTableAndConnection();

            if (Cache::get($cache_key) === true && $connection->getSchemaBuilder()->hasTable($modules_table)) {
                return true;
            }

            if (Cache::has($cache_key)) {
                Cache::forget($cache_key);
            }

            if (! $connection->getSchemaBuilder()->hasTable($modules_table)) {
                return false;
            }

            // A gate re-verified with hasTable() above, kept for an hour like the module statuses, never for good.
            Cache::put($cache_key, true, 3600);

            return true;
        } catch (Throwable $e) {
            self::reportFallback($e);

            return false;
        }
    }

    /**
     * The name every installed module declares in its `module.json`, in every scanned path, whatever its directory is called.
     *
     * Reads the manifests without building modules: building one resolves the activator, and this runs while the
     * activator itself is being built. A repository that does not read manifests from disk lists none.
     *
     * @return array<int,string>
     *
     * @psalm-return list<string>
     */
    public static function getAllModulesNames(): array
    {
        $repository = self::repository();

        if (! $repository instanceof FileRepository) {
            return [];
        }

        $names = [];

        foreach ($repository->getModuleJsonFiles() as $file) {
            $name = $file['json']->get('name');

            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Creates a row for every module on disk that has none. Existing rows are left alone.
     * Query builder only, no Eloquent, so it is safe while the app is still booting.
     *
     * A new row takes its status from the statuses file of Nwidart's file activator when that file exists: a module
     * the file does not enable, or does not list, is inactive. The file is what `laraplate:install` writes, so the
     * module choice survives the switch from the file activator to this one. Without the file every new row is
     * active. Core is always active.
     */
    public static function syncModules(): void
    {
        [$modules_table, $connection] = self::modulesTableAndConnection();

        $known = self::strings($connection->table($modules_table)->pluck('name'));
        $missing = array_values(array_diff(self::getAllModulesNames(), $known));

        if ($missing === []) {
            return;
        }

        $statuses = self::fileStatuses();
        $now = now();
        $created = [];

        foreach ($missing as $name) {
            $active = $statuses === null || $name === ModuleRecord::CORE || ($statuses[$name] ?? false) === true;

            if (self::insertIfMissing($connection, $modules_table, $name, $active, $now)) {
                $created[] = $name;
            }
        }

        if ($created !== []) {
            Log::info("Created module records '{names}'", ['names' => implode(', ', $created)]);
        }
    }

    /**
     * Writes the module choice of an install run into the modules table and flushes the cached statuses.
     *
     * Core and the `$enabled` modules are switched on, whether their rows exist or not, also when a concurrent
     * session writes one of their rows first. A module of `$statuses` with no row gets one, with its status there. Every other existing row is left alone: once the table exists it holds
     * what `module:make`, `module:enable`, `module:disable` and the backoffice set, which the statuses file never
     * learns. Returns the statuses it changed, or null when the modules table does not exist.
     *
     * @param  array<string, bool>  $statuses  The status of a new row, by module name.
     * @param  list<string>  $enabled  The modules to switch on.
     * @return array<string, bool>|null
     */
    public static function storeStatuses(array $statuses, array $enabled): ?array
    {
        [$modules_table, $connection] = self::modulesTableAndConnection();

        if (! $connection->getSchemaBuilder()->hasTable($modules_table)) {
            return null;
        }

        $current = [];

        foreach ($connection->table($modules_table)->pluck('is_active', 'name') as $name => $active) {
            $current[(string) $name] = (bool) $active;
        }

        $switch_on = [ModuleRecord::CORE, ...$enabled];
        $wanted = $statuses;

        foreach ($switch_on as $name) {
            $wanted[$name] = true;
        }

        $changed = [];
        $now = now();

        foreach ($wanted as $name => $active) {
            $switched_on = in_array($name, $switch_on, true);

            if (! array_key_exists($name, $current)) {
                if (self::insertIfMissing($connection, $modules_table, $name, $active, $now)) {
                    $changed[$name] = $active;

                    continue;
                }

                // A concurrent session wrote the row first. Its status stays, unless the run switches the module on.
                if (! $switched_on) {
                    continue;
                }
            } elseif ($current[$name] || ! $switched_on) {
                continue;
            }

            if ($connection->table($modules_table)->where('name', $name)->where('is_active', false)->update(['is_active' => true, 'updated_at' => $now]) > 0) {
                $changed[$name] = true;
            }
        }

        self::flushStatusesCache();

        return $changed;
    }

    public static function flushStatusesCache(): void
    {
        $driver = config('modules.cache.driver');

        Cache::store(is_string($driver) ? $driver : null)->forget(self::cacheKey());
    }

    #[Override]
    public function reset(): void
    {
        [$modules_table, $connection] = self::modulesTableAndConnection();

        $connection->table($modules_table)->update(['is_active' => true, 'updated_at' => now()]);

        $this->modulesStatuses = self::getAllModulesNames();
        self::flushStatusesCache();
    }

    #[Override]
    public function enable(Module $module): void
    {
        $this->setActiveByName($module->getName(), true);
    }

    #[Override]
    public function disable(Module $module): void
    {
        $this->setActiveByName($module->getName(), false);
    }

    #[Override]
    public function hasStatus(Module|string $module, bool $status): bool
    {
        $name = $module instanceof Module ? $module->getName() : $module;

        return $status === in_array($name, $this->modulesStatuses, true);
    }

    #[Override]
    public function setActive(Module $module, bool $active): void
    {
        $this->setActiveByName($module->getName(), $active);
    }

    #[Override]
    public function setActiveByName(string $name, bool $active): void
    {
        if (! $active && $name === ModuleRecord::CORE) {
            throw new LogicException('The Core module cannot be disabled.');
        }

        [$modules_table, $connection] = self::modulesTableAndConnection();

        $now = now();
        $updated = $connection->table($modules_table)
            ->where('name', $name)
            ->update(['is_active' => $active, 'updated_at' => $now]);

        // A concurrent session that wrote the row between the update and the insert does not keep its status.
        if ($updated === 0 && ! self::insertIfMissing($connection, $modules_table, $name, $active, $now)) {
            $connection->table($modules_table)->where('name', $name)->update(['is_active' => $active, 'updated_at' => $now]);
        }

        $this->modulesStatuses = array_values(array_filter(
            $this->modulesStatuses,
            static fn (string $active_name): bool => $active_name !== $name,
        ));

        if ($active) {
            $this->modulesStatuses[] = $name;
        }

        self::flushStatusesCache();
    }

    /**
     * A deleted module loses its row, so it no longer shows up in the panel.
     */
    #[Override]
    public function delete(Module $module): void
    {
        $name = $module->getName();

        if ($name === ModuleRecord::CORE) {
            throw new LogicException('The Core module cannot be deleted.');
        }

        [$modules_table, $connection] = self::modulesTableAndConnection();

        $connection->table($modules_table)->where('name', $name)->delete();

        $this->modulesStatuses = array_values(array_filter(
            $this->modulesStatuses,
            static fn (string $active_name): bool => $active_name !== $name,
        ));
        self::flushStatusesCache();
    }

    /**
     * Inserts the row of a module that has none and tells whether it did. An existing row is never touched: a row a
     * concurrent process wrote first is as live as any other. {@see InsertIfMissing} picks the statement the engine has.
     */
    private static function insertIfMissing(Connection $connection, string $table, string $name, bool $active, CarbonInterface $now): bool
    {
        return new InsertIfMissing($connection)->insert($table, [
            'name' => $name,
            'is_active' => $active,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['name']);
    }

    /**
     * Reports, once per application and so once per process, that the check of the modules table failed: a warning
     * that names the error class and its message, and a {@see ModuleActivatorFellBack} event. The event waits for the
     * boot, because the check runs while the providers register, before any listener exists. A listener that throws
     * is logged by its class only, so it cannot break the boot the fallback keeps going.
     */
    private static function reportFallback(Throwable $exception): void
    {
        $app = app();

        if ($app->bound(self::FALLBACK_REPORTED_BINDING)) {
            return;
        }

        $app->instance(self::FALLBACK_REPORTED_BINDING, true);

        $event = new ModuleActivatorFellBack($exception::class, self::withoutCredentials($exception->getMessage()));

        Log::warning(sprintf(
            'The modules table could not be checked, so the module statuses are read from the statuses file. %s: %s',
            $event->exceptionClass,
            $event->message,
        ), ['error' => $event->exceptionClass]);

        $app->booted(static function () use ($event): void {
            try {
                event($event);
            } catch (Throwable $exception) {
                Log::warning(sprintf('A listener of %s failed: %s', ModuleActivatorFellBack::class, $exception::class));
            }
        });
    }

    /**
     * The message with its credentials masked. Usernames stay.
     *
     * - Every password of the database and Redis configuration, at any depth (`options.parameters`, `clusters`)
     *   and longest first, so a password that holds another one is masked whole.
     * - Every DSN pair whose key ends in `password` or `pwd`, whatever joins a prefix to it (`db_password=`,
     *   `user-password=`). An ODBC braced value (`PWD={p;w}`, `}}` inside) and a quoted value are masked whole; one
     *   left open is masked to the end of the message.
     * - The user information of every URL, up to the last `@` on its line before another URL, so an unencoded
     *   `/`, `@` or blank in it is masked too. On a line that also holds an `@` after a URL without user
     *   information, the mask runs to that `@`: it can hide more than the password, never less.
     */
    private static function withoutCredentials(string $message): string
    {
        $passwords = [];

        foreach (['database.connections', 'database.redis'] as $key) {
            $configuration = config($key);
            $passwords = [...$passwords, ...self::passwordsIn(is_array($configuration) ? $configuration : [])];
        }

        $passwords = array_values(array_unique($passwords));
        usort($passwords, static fn (string $first, string $second): int => mb_strlen($second) <=> mb_strlen($first));

        $message = str_replace($passwords, '***', $message);
        $message = (string) preg_replace(self::DSN_PASSWORD_PATTERN, '$1=***', $message);

        return (string) preg_replace(self::URL_USER_INFORMATION_PATTERN, '$1***@', $message);
    }

    /**
     * Every non-empty string under a `password` key of the configuration, at any depth.
     *
     * @param  array<array-key, mixed>  $configuration
     * @return list<string>
     */
    private static function passwordsIn(array $configuration): array
    {
        $passwords = [];

        foreach ($configuration as $key => $value) {
            if (is_array($value)) {
                $passwords = [...$passwords, ...self::passwordsIn($value)];
            } elseif (is_string($key) && mb_strtolower($key) === 'password' && is_string($value) && $value !== '') {
                $passwords[] = $value;
            }
        }

        return $passwords;
    }

    private static function cacheKey(): string
    {
        $key = config('modules.activators.database.cache-key', 'modules_db_activator_statuses');

        return is_string($key) ? $key : 'modules_db_activator_statuses';
    }

    /**
     * The module repository the application binds, whichever implementation it is.
     */
    private static function repository(): RepositoryInterface
    {
        return app(RepositoryInterface::class);
    }

    /**
     * The strings among the values, in order.
     *
     * @param  iterable<mixed>  $values
     * @return list<string>
     */
    private static function strings(iterable $values): array
    {
        $strings = [];

        foreach ($values as $value) {
            if (is_string($value)) {
                $strings[] = $value;
            }
        }

        return $strings;
    }

    /**
     * What the statuses file of Nwidart's file activator holds, or null when there is no such file or it is not a
     * JSON object.
     *
     * @return array<array-key, mixed>|null
     */
    private static function fileStatuses(): ?array
    {
        $file = config('modules.activators.file.statuses-file');
        $file = is_string($file) && $file !== '' ? $file : base_path('modules_statuses.json');

        if (! is_file($file)) {
            return null;
        }

        $statuses = json_decode((string) file_get_contents($file), true);

        return is_array($statuses) ? $statuses : null;
    }

    /**
     * @return array{string, Connection}
     */
    private static function modulesTableAndConnection(): array
    {
        $model = self::$MODEL_NAME;

        // Runs while providers are still being registered, before Eloquent has an
        // event dispatcher. Booting the model here would make it register its
        // observers against a missing dispatcher, and HasEvents drops them
        // silently, so the model would stay observer-less for the whole request.
        $prototype = new ReflectionClass($model)->newInstanceWithoutConstructor();

        /** @var DatabaseManager $database_manager */
        $database_manager = app()->make('db');

        return [
            $prototype->getTable(),
            $database_manager->connection($prototype->getConnectionName()),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function readStatuses(): array
    {
        [$modules_table, $connection] = self::modulesTableAndConnection();

        if (! $connection->getSchemaBuilder()->hasTable($modules_table)) {
            return self::getAllModulesNames();
        }

        self::syncModules();

        return self::strings($connection->table($modules_table)->where('is_active', true)->pluck('name'));
    }

    /**
     * @return array<int, string>
     */
    private function getModulesStatuses(): array
    {
        if (! $this->configs->get('modules.cache.enabled')) {
            return $this->readStatuses();
        }

        $driver = $this->configs->get('modules.cache.driver');

        return Cache::store(is_string($driver) ? $driver : null)->remember($this->cacheKey, $this->cacheLifetime, $this->readStatuses(...));
    }

    private function config(string $key, mixed $default = null): mixed
    {
        return $this->configs->get('modules.activators.database.' . $key, $default);
    }
}
