<?php

declare(strict_types=1);

namespace Laraplate\Core\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laraplate\Core\Overrides\RouteServiceProvider as ServiceProvider;
use Override;

final class RouteServiceProvider extends ServiceProvider
{
    #[Override]
    protected string $name = 'Core';

    /**
     * Called before routes are registered.
     *
     * Register any model bindings or pattern based filters.
     */
    #[Override]
    public function boot(): void
    {
        parent::boot();

        // Rate limiters for Core module queues
        RateLimiter::for('versions', static function () {
            return Limit::perMinute(120); // 120 version jobs per minute (2 per second)
        });

        RateLimiter::for('translations', static function (object $job): Limit {
            return Limit::perMinute(30); // 30 job al minuto
        });

        RateLimiter::for('embeddings', static function (): Limit {
            // Configurable so a bulk backfill can be sped up without a code change;
            // default 10/min (0.16/s) keeps a fragile embedding service from saturating.
            return Limit::perMinute((int) config('core.queue_rate_limits.embeddings', 10));
        });

        RateLimiter::for('indexing', static fn () => app()->environment('production') ? [
            // Per worker process: the key carries host and pid so workers do not share one bucket
            Limit::perMinute((int) config('core.queue_rate_limits.indexing_per_worker', 300))
                ->by('indexing.worker.' . gethostname() . '.' . getmypid()),
            // Global limit for all workers
            Limit::perMinute((int) config('core.queue_rate_limits.indexing_global', 1200))
                ->by('indexing.global'),
        ] : Limit::perMinute(60));
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     */
    #[Override]
    protected function mapWebRoutes(): void
    {
        // Registered eagerly on purpose: dev.php declares `swagger/{filename}`, the same
        // URI+method the wotz/laravel-swagger-ui package declares. On a URI collision the
        // RouteCollection keeps the LAST route added, and the package's one must win — it
        // carries the `EnsureUserIsAuthorized` middleware, and CoreServiceProvider binds
        // OpenApiJsonController to DocsController so the merged spec is served from it.
        Route::middleware('web')
            ->namespace($this->namespace)
            ->name($this->getPrefix() . '.')
            ->group([
                module_path($this->name, '/routes/dev.php'),
            ]);

        // Core boots first (module.json priority 0) so other modules can build on its bindings,
        // but Laravel matches routes in registration order with no notion of specificity. The
        // remaining Core routes therefore register in `booted`, after every module provider:
        // otherwise the generic CRUD catch-all (`app/crud/{verb}/{module}/{entity}`) would
        // shadow module-specific routes of the same shape, e.g. `app/crud/select/ai/conversations`.
        $this->app->booted(function (): void {
            $this->registerDeferredWebRoutes();
        });
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     */
    #[Override]
    protected function mapApiRoutes(): void
    {
        // Deferred for the same reason as mapWebRoutes().
        $this->app->booted(function (): void {
            $this->registerApiRoutes();
        });
    }

    private function registerDeferredWebRoutes(): void
    {
        $name_prefix = $this->getPrefix();
        $route_prefix = 'app';

        Route::middleware('auth')
            ->prefix($route_prefix . '/auth')
            ->name($name_prefix . '.')
            ->namespace($this->namespace)
            ->group(module_path($this->name, '/routes/auth.php'));

        Route::middleware('info')
            ->name($name_prefix . '.')
            ->prefix($route_prefix)
            ->namespace($this->namespace)
            ->group(module_path($this->name, '/routes/info.php'));

        // fake reset password for fortify notifications generation. Url can be modified, but name must be 'password.reset' !!
        Route::get($route_prefix . '/auth/reset-password', static fn () => abort(Response::HTTP_MOVED_PERMANENTLY))->name('password.reset');

        // Loads routes/web.php, which holds the generic CRUD catch-all. Kept last so the more
        // specific Core routes above win the match.
        parent::mapWebRoutes();
    }

    private function registerApiRoutes(): void
    {
        $name_prefix = $this->getPrefix();
        $route_prefix = 'api';

        Route::prefix($route_prefix . '/v1')
            ->middleware([$route_prefix, 'api_access'])
            ->name(sprintf('%s.%s.', $name_prefix, $route_prefix))
            ->namespace($this->namespace)
            ->group([
                module_path($this->name, '/routes/crud.php'),
                module_path($this->name, '/routes/api.php'),
            ]);
    }
}
