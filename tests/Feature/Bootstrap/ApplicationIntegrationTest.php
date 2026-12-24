<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Routing\Router;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\ImpersonateServiceProvider;
use Laraplate\Core\Overrides\ContextualValidationException;
use Laraplate\Core\Overrides\ContextualValidator;
use Laraplate\Core\Providers\ApplicationIntegrationServiceProvider;
use Laraplate\Core\Tests\Stubs\Overrides\CoreConfigWithoutApplicationFilesServiceProvider;

afterEach(function (): void {
    TrustProxies::flushState();
});

it('defines the auth and info middleware groups in order', function (): void {
    $groups = Route::getMiddlewareGroups();

    expect($groups['auth'])->toBe([
        Illuminate\Auth\Middleware\Authenticate::class,
        Illuminate\Cookie\Middleware\EncryptCookies::class,
        Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        StartSession::class,
        Illuminate\View\Middleware\ShareErrorsFromSession::class,
        Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        Illuminate\Routing\Middleware\SubstituteBindings::class,
        'auth.session',
    ])->and($groups['info'])->toBe([
        Illuminate\Cookie\Middleware\EncryptCookies::class,
        Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        StartSession::class,
        Illuminate\View\Middleware\ShareErrorsFromSession::class,
        Illuminate\Routing\Middleware\SubstituteBindings::class,
    ]);
});

it('keeps the middleware an application already put in the groups and adds each Laraplate one once', function (): void {
    $router = app(Router::class);
    $router->middlewareGroup('auth', ['throttle:auth', StartSession::class]);
    $router->middlewareGroup('info', [StartSession::class]);
    $provider = new ApplicationIntegrationServiceProvider(app());

    $provider->register();
    $provider->register();

    $groups = $router->getMiddlewareGroups();

    expect($groups['auth'])->toBe([
        Illuminate\Auth\Middleware\Authenticate::class,
        'throttle:auth',
        StartSession::class,
        Illuminate\Cookie\Middleware\EncryptCookies::class,
        Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        Illuminate\View\Middleware\ShareErrorsFromSession::class,
        Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        Illuminate\Routing\Middleware\SubstituteBindings::class,
        'auth.session',
    ])->and($groups['info'])->toBe([
        StartSession::class,
        Illuminate\Cookie\Middleware\EncryptCookies::class,
        Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        Illuminate\View\Middleware\ShareErrorsFromSession::class,
        Illuminate\Routing\Middleware\SubstituteBindings::class,
    ]);
});

describe('the log entry of a reported exception', function (): void {
    beforeEach(function (): void {
        // Validation exceptions are not reported by default: the handler reports them here, so the logger sees them.
        $handler = app(ExceptionHandler::class);
        assert($handler instanceof Handler);
        $handler->stopIgnoring(ValidationException::class);
        Log::spy();
    });

    it('carries the validation context of a validation exception', function (): void {
        $validator = validator(['email' => 'nope'], ['email' => 'email']);

        report(new ValidationException($validator));

        Log::shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => array_key_exists('validation_summary', $context)
                && ! array_key_exists('validation_context', $context)
                && array_key_exists('email', $context['validation_errors'] ?? []),
        );
    });

    it('carries the log context of a contextual validation exception', function (): void {
        $validator = validator(['email' => 'nope'], ['email' => 'email']);

        expect($validator)->toBeInstanceOf(ContextualValidator::class);

        $validator->withLogContext(['source' => 'test']);

        report(new ContextualValidationException($validator));

        Log::shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => ($context['validation_context'] ?? null) === ['source' => 'test'],
        );
    });

    it('carries no validation context for another exception', function (): void {
        report(new RuntimeException('boom'));

        Log::shouldHaveReceived('error')->once()->withArgs(
            static fn (string $message, array $context): bool => $message === 'boom' && ! array_key_exists('validation_summary', $context),
        );
    });
});

describe('the retry_after warning', function (): void {
    beforeEach(function (): void {
        config([
            'horizon.defaults' => ['supervisor-short' => ['timeout' => 30], 'supervisor-long' => ['timeout' => 600]],
            'horizon.environments' => ['production' => ['supervisor-short' => ['timeout' => 60]]],
        ]);
        Log::spy();
    });

    it('warns when retry_after does not exceed the longest Horizon timeout', function (int $retry_after): void {
        config(['queue.connections.redis' => ['driver' => 'redis', 'retry_after' => $retry_after]]);

        event(new WorkerStarting('redis', 'default', new WorkerOptions));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message): bool => str_contains($message, sprintf('retry_after %d, not above the longest Horizon supervisor timeout 600', $retry_after)),
        );
    })->with(['below' => [60], 'equal' => [600]]);

    it('stays quiet when retry_after exceeds the longest Horizon timeout', function (): void {
        config(['queue.connections.redis' => ['driver' => 'redis', 'retry_after' => 601]]);

        event(new WorkerStarting('redis', 'default', new WorkerOptions));

        Log::shouldNotHaveReceived('warning');
    });

    it('takes the timeout of a supervisor of an environment when it is the longest', function (): void {
        config([
            'horizon.environments' => ['production' => ['supervisor-long' => ['timeout' => 900]]],
            'queue.connections.redis' => ['driver' => 'redis', 'retry_after' => 601],
        ]);

        event(new WorkerStarting('redis', 'default', new WorkerOptions));

        Log::shouldHaveReceived('warning')->once()->withArgs(
            static fn (string $message): bool => str_contains($message, 'retry_after 601, not above the longest Horizon supervisor timeout 900'),
        );
    });
});

it('trusts proxies only when TRUSTED_PROXIES is set and lists the address', function (?string $trusted, bool $expected_secure): void {
    TrustProxies::flushState();
    Route::middleware('web')->get('/__scheme-probe', fn () => response()->json([
        'secure' => request()->isSecure(),
        'root' => url('/'),
    ]));
    config()->set('app.trusted_proxies', $trusted);

    (new ApplicationIntegrationServiceProvider(app()))->boot();

    $response = test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->get('http://laraplate.local/__scheme-probe', ['X-Forwarded-Proto' => 'https']);

    $response->assertOk();
    expect($response->json('secure'))->toBe($expected_secure)
        ->and($response->json('root'))->toStartWith($expected_secure ? 'https://' : 'http://');
})->with([
    'unset keeps the default' => [null, false],
    'empty keeps the default' => ['', false],
    'set trusts the proxy' => ['10.0.0.1', true],
    'a list trusts each address' => ['127.0.0.1,10.0.0.1', true],
    'another address is not trusted' => ['10.0.0.2', false],
]);

it('gets impersonation from package discovery', function (): void {
    expect(app()->getProviders(ImpersonateServiceProvider::class))->not->toBeEmpty()
        ->and(file_get_contents(base_path('bootstrap/providers.php')))->not->toContain('ImpersonateServiceProvider');
});

it('merges trusted_proxies from the Core config when the application config lacks it', function (): void {
    $stock = config('app');
    unset($stock['trusted_proxies']);
    config(['app' => $stock]);

    new CoreConfigWithoutApplicationFilesServiceProvider(app())->mergeCoreFile('app');

    expect(config('app'))->toHaveKey('trusted_proxies')
        ->and(config('app.trusted_proxies'))->toBe(env('TRUSTED_PROXIES'));
});
