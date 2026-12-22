<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Redis\RedisServiceProvider;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\TranslationServiceProvider;
use Laraplate\Core\Install\Console\InstallCommand;
use Laraplate\Core\Install\Console\QueuesCommand;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Providers\CoreServiceProvider;
use Override;

/**
 * The only provider Composer discovers for Core. It offers `laraplate:install` before Laraplate is set up,
 * and registers the framework providers the module activator reads through before the module repository runs.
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
     * Register the early framework providers, in the order the application hook used to register them.
     */
    #[Override]
    public function register(): void
    {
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
    }

    /**
     * Register the commands and announce the missing setup. The notice goes to stderr so that machine-readable
     * output of `artisan list --format=json` and `package:discover` stays intact.
     */
    public function boot(): void
    {
        $this->commands([InstallCommand::class, QueuesCommand::class]);

        if ($this->app->runningInConsole() && ! $this->app->providerIsLoaded(CoreServiceProvider::class)) {
            $this->announce();
        }
    }

    private function announce(): void
    {
        $stream = $this->app->bound(self::NOTICE_STREAM_BINDING) ? $this->app->make(self::NOTICE_STREAM_BINDING) : STDERR;

        if (is_resource($stream)) {
            fwrite($stream, self::NOTICE . PHP_EOL);
        }
    }
}
