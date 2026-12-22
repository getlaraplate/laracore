<?php

declare(strict_types=1);

namespace Laraplate\Core\Providers;

use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\ValidationException;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Laraplate\Core\Helpers\ValidationExceptionDescriber;
use Laraplate\Core\Overrides\ContextualValidationException;
use Override;
use Throwable;

/**
 * Carries what a Laraplate application needs from its bootstrap, so that the application skeleton does not:
 * the `auth` and `info` middleware groups, the validation context of the exception handler, the worker
 * `retry_after` warning and the trusted proxies.
 */
final class ApplicationIntegrationServiceProvider extends ServiceProvider
{
    /**
     * Defines the middleware groups and the exception context.
     *
     * The groups are defined while providers register, before any module boots and loads its routes.
     */
    #[Override]
    public function register(): void
    {
        $this->registerMiddlewareGroups();
        $this->registerValidationContext();
    }

    /**
     * Warns about a low `retry_after` and applies the trusted proxies.
     *
     * Trusted proxies are configured here, not in `bootstrap/app.php`, because the middleware callback of the
     * application builder runs before the configuration repository is loaded. They apply only when
     * `app.trusted_proxies` is set.
     */
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            Event::listen(WorkerStarting::class, $this->warnWhenRetryAfterIsTooLow(...));
        }

        $trusted_proxies = config('app.trusted_proxies');

        if (! is_string($trusted_proxies) || $trusted_proxies === '') {
            return;
        }

        TrustProxies::at($trusted_proxies);

        $this->trustProxiesDuringBoot();
    }

    /**
     * The "auth" group shadows the "auth" alias (see MiddlewareNameResolver), so `Authenticate` is prepended and
     * `Route::middleware('auth')` really requires a logged-in user. Both calls skip middleware already present.
     */
    private function registerMiddlewareGroups(): void
    {
        $router = $this->app->make(Router::class);

        $session_stack = [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
        ];

        foreach ([...$session_stack, PreventRequestForgery::class, SubstituteBindings::class, 'auth.session'] as $middleware) {
            $router->pushMiddlewareToGroup('auth', $middleware);
        }

        $router->prependMiddlewareToGroup('auth', Authenticate::class);

        foreach ([...$session_stack, SubstituteBindings::class] as $middleware) {
            $router->pushMiddlewareToGroup('info', $middleware);
        }
    }

    private function registerValidationContext(): void
    {
        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler): void {
            if (! $handler instanceof Handler) {
                return;
            }

            $handler->buildContextUsing(static function (Throwable $exception, array $context): array {
                if (! $exception instanceof ValidationException) {
                    return $context;
                }

                $validation_context = [
                    'validation_summary' => ValidationExceptionDescriber::describe($exception),
                    'validation_errors' => $exception->errors(),
                ];

                if ($exception instanceof ContextualValidationException) {
                    $validation_context['validation_context'] = $exception->context();
                }

                return array_merge($context, $validation_context);
            });
        });
    }

    /**
     * Warns, once per worker start, when the redis `retry_after` is not above the longest Horizon supervisor
     * `timeout`: such a job is handed out a second time while the first run is still going. A `.env` deployed
     * before the default became 1000 keeps its old `REDIS_QUEUE_RETRY_AFTER`, which this makes visible.
     */
    private function warnWhenRetryAfterIsTooLow(WorkerStarting $event): void
    {
        if (config('queue.connections.' . $event->connectionName . '.driver') !== 'redis') {
            return;
        }

        $configured = config('queue.connections.' . $event->connectionName . '.retry_after');
        $retry_after = is_numeric($configured) ? (int) $configured : 0;
        $longest_timeout = $this->longestHorizonTimeout();

        if ($retry_after > $longest_timeout) {
            return;
        }

        Log::warning(sprintf(
            'Queue connection "%s" has retry_after %d, not above the longest Horizon supervisor timeout %d: raise REDIS_QUEUE_RETRY_AFTER or long jobs run twice.',
            $event->connectionName,
            $retry_after,
            $longest_timeout,
        ));
    }

    private function longestHorizonTimeout(): int
    {
        $supervisors = array_merge(
            array_values((array) config('horizon.defaults')),
            ...array_values(array_map(static fn (mixed $environment): array => is_array($environment) ? array_values($environment) : [], (array) config('horizon.environments'))),
        );

        return (int) max([0, ...array_map(
            static fn (mixed $supervisor): int => is_array($supervisor) && is_numeric($supervisor['timeout'] ?? null) ? (int) $supervisor['timeout'] : 0,
            $supervisors,
        )]);
    }

    /**
     * Apply the trusted proxy headers to the current request while providers boot.
     *
     * The global TrustProxies middleware only runs after every provider has booted, so URLs built during boot
     * (Filament panel assets, for instance) would otherwise keep the proxied scheme, which the browser then
     * blocks as mixed content behind TLS.
     */
    private function trustProxiesDuringBoot(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        $request = $this->app->make('request');

        (new TrustProxies)->handle($request, static fn (Request $trusted_request): Request => $trusted_request);

        $this->app->make('url')->setRequest($request);
    }
}
