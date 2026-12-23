<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Closure;
use Easi\DB2\DB2ServiceProvider;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Redis\RedisServiceProvider;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\TranslationServiceProvider;
use Illuminate\Validation\DatabasePresenceVerifier;
use Illuminate\Validation\PresenceVerifierInterface;
use Laraplate\Core\Database\Oracle\OracleConnectionResolver;
use Laraplate\Core\Install\Console\InstallCommand;
use Laraplate\Core\Install\Console\QueuesCommand;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Providers\CoreServiceProvider;
use Nwidart\Modules\LaravelModulesServiceProvider;
use Override;
use Yajra\Oci8\Oci8ServiceProvider;
use Yajra\Oci8\Oci8ValidationServiceProvider;
use Yajra\Oci8\Validation\Oci8DatabasePresenceVerifier;

/**
 * The only provider Composer discovers for Core. It offers `laraplate:install` before Laraplate is set up,
 * and registers the framework providers the module activator reads through before the module repository runs,
 * with the database drivers of the default connection it opens.
 */
final class LaraplateBootstrapServiceProvider extends ServiceProvider
{
    /**
     * The container binding that overrides the stream the setup notice is written to.
     */
    public const string NOTICE_STREAM_BINDING = 'laraplate.bootstrap.notice-stream';

    /**
     * The line printed in the console while Core is not loaded.
     */
    public const string NOTICE = 'Laraplate is installed but not set up. Run: php artisan laraplate:install';

    /**
     * The line printed in the console when nwidart/laravel-modules registered before the early providers.
     */
    public const string LATE_NOTICE = 'Laraplate registered after nwidart/laravel-modules, so the module activator could not read the cache or the modules table. Register Redis and the cache before the package providers, in a beforeBootstrapping(RegisterProviders::class) hook in bootstrap/app.php.';

    /**
     * The container binding that overrides the check of a loaded PHP extension, a `Closure(string): bool`.
     */
    public const string EXTENSION_CHECK_BINDING = 'laraplate.bootstrap.extension-loaded';

    /**
     * Register the providers of the oci8 and Db2 drivers, each when its extension is loaded and its package is
     * installed. Both are kept out of package discovery, so they never load where their extension is missing.
     *
     * They are registered before the module repository, because its activator opens the default connection while it
     * registers. A consumer reaches this from {@see register()}, discovered before nwidart/laravel-modules; the host,
     * which lists this provider in `bootstrap/providers.php` after the package providers, from its early hook in
     * `bootstrap/app.php`.
     *
     * The Db2 provider extends the connections it finds in the configuration by name. With `$afterCoreConfiguration`,
     * once Core's `config/database.php` is merged, a Db2 provider registered earlier registers again, so the
     * connections only Core declares get their driver too.
     *
     * The oci8 validation provider extends Illuminate's deferred `ValidationServiceProvider`. Discovered, it replaced
     * Illuminate's as the deferred owner of `validator` and `validation.presence`; registered here, Illuminate's still
     * owns them and rebinds `validation.presence` the first time `validator` is resolved. A container extender
     * survives that rebind, so it keeps Oracle's case-insensitive presence verifier in place of Illuminate's default.
     *
     * The oci8 connection resolver is wrapped by {@see OracleConnectionResolver} at once, before the activator opens a
     * connection, so that an Oracle connection stores and reads milliseconds unless its own configuration sets the
     * session's timestamp format.
     */
    public static function registerDatabaseDrivers(Application $app, bool $afterCoreConfiguration = false): void
    {
        $check = $app->bound(self::EXTENSION_CHECK_BINDING) ? $app->make(self::EXTENSION_CHECK_BINDING) : null;
        $loaded = $check instanceof Closure ? $check : extension_loaded(...);

        if ($loaded('oci8') && class_exists(Oci8ServiceProvider::class) && class_exists(Oci8ValidationServiceProvider::class)) {
            $app->register(Oci8ServiceProvider::class);
            OracleConnectionResolver::wrapRegistered();

            if ($app->getProviders(Oci8ValidationServiceProvider::class) === []) {
                $app->register(Oci8ValidationServiceProvider::class);
                $app->extend('validation.presence', static fn (PresenceVerifierInterface $verifier, Container $container): PresenceVerifierInterface => $verifier::class === DatabasePresenceVerifier::class
                    ? new Oci8DatabasePresenceVerifier($container->make('db'))
                    : $verifier);
            }
        }

        if ($loaded('pdo_odbc') && class_exists(DB2ServiceProvider::class)) {
            $app->register(DB2ServiceProvider::class, $afterCoreConfiguration && $app->getProviders(DB2ServiceProvider::class) !== []);
        }
    }

    /**
     * Register the early framework providers, in the order the application hook used to register them, then the
     * database drivers.
     *
     * Two of the four are load-bearing. The cache: the activator reads the module statuses through it, and the
     * `database` activator fails without it while the `multi` one falls back to the statuses file. Redis: a Redis
     * cache store needs it. The filesystem and the translator are kept for parity with the hook and do no harm.
     *
     * They come early only because Composer sorts `getlaraplate/laracore` before `nwidart/laravel-modules` in
     * `vendor/composer/installed.json`, so package discovery registers this provider first. When the module
     * repository has registered already and Redis or the cache did not come before it, the console prints
     * {@see LATE_NOTICE}.
     */
    #[Override]
    public function register(): void
    {
        if ($this->app->runningInConsole() && $this->cameAfterModules()) {
            $this->announce(self::LATE_NOTICE);
        }

        $this->app->bind(PlatformFacts::class, RuntimePlatformFacts::class);
        $this->app->bind(ProcessRunner::class, SymfonyProcessRunner::class);
        $this->app->bind(ModuleDependencies::class, ComposerModuleDependencies::class);

        foreach ([
            RedisServiceProvider::class,
            CacheServiceProvider::class,
            FilesystemServiceProvider::class,
            TranslationServiceProvider::class,
        ] as $provider) {
            $this->app->register($provider);
        }

        self::registerDatabaseDrivers($this->app);
    }

    /**
     * Register the commands and announce the missing setup. The notice goes to stderr so that machine-readable
     * output of `artisan list --format=json` and `package:discover` stays intact.
     */
    public function boot(): void
    {
        $this->commands([InstallCommand::class, QueuesCommand::class]);

        if ($this->app->runningInConsole() && ! $this->app->providerIsLoaded(CoreServiceProvider::class)) {
            $this->announce(self::NOTICE);
        }
    }

    /**
     * Write the line to stderr, or to the stream bound as {@see NOTICE_STREAM_BINDING}.
     */
    private function announce(string $line): void
    {
        $stream = $this->app->bound(self::NOTICE_STREAM_BINDING) ? $this->app->make(self::NOTICE_STREAM_BINDING) : STDERR;

        if (is_resource($stream)) {
            fwrite($stream, $line . PHP_EOL);
        }
    }

    /**
     * Whether nwidart/laravel-modules registered before Redis or the cache, or without them, so its activator read the
     * module statuses too early.
     */
    private function cameAfterModules(): bool
    {
        $registered = array_values($this->app->getProviders(ServiceProvider::class));
        $position = static function (string $class) use ($registered): ?int {
            foreach ($registered as $index => $provider) {
                if ($provider instanceof $class) {
                    return $index;
                }
            }

            return null;
        };
        $modules = $position(LaravelModulesServiceProvider::class);

        if ($modules === null) {
            return false;
        }

        foreach ([RedisServiceProvider::class, CacheServiceProvider::class] as $early) {
            $index = $position($early);

            if ($index === null || $index > $modules) {
                return true;
            }
        }

        return false;
    }
}
