<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Queue\Events\WorkerStarting;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Lab404\Impersonate\ImpersonateServiceProvider;
use Laraplate\Core\Overrides\ContextualValidationException;
use Laraplate\Core\Overrides\ContextualValidator;
use Laraplate\Core\Providers\ApplicationIntegrationServiceProvider;

afterEach(function (): void {
    TrustProxies::flushState();
});

it('defines the auth and info middleware groups in order', function (): void {
    $groups = Route::getMiddlewareGroups();

    expect($groups['auth'])->toBe([
        Illuminate\Auth\Middleware\Authenticate::class,
        Illuminate\Cookie\Middleware\EncryptCookies::class,
        Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        Illuminate\Session\Middleware\StartSession::class,
        Illuminate\View\Middleware\ShareErrorsFromSession::class,
        Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
        Illuminate\Routing\Middleware\SubstituteBindings::class,
        'auth.session',
    ])->and($groups['info'])->toBe([
        Illuminate\Cookie\Middleware\EncryptCookies::class,
        Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        Illuminate\Session\Middleware\StartSession::class,
        Illuminate\View\Middleware\ShareErrorsFromSession::class,
        Illuminate\Routing\Middleware\SubstituteBindings::class,
    ]);
});

/**
 * @return array<string, mixed>
 */
function exceptionContextFor(Throwable $exception): array
{
    $handler = app(ExceptionHandler::class);

    return Closure::bind(
        fn (): array => $this->exceptionContext($exception),
        $handler,
        $handler::class,
    )();
}

it('adds the validation context to a validation exception', function (): void {
    $validator = validator(['email' => 'nope'], ['email' => 'email']);
    $exception = new ValidationException($validator);

    $context = exceptionContextFor($exception);

    expect($context)->toHaveKeys(['validation_summary', 'validation_errors'])
        ->and($context)->not->toHaveKey('validation_context')
        ->and($context['validation_errors'])->toHaveKey('email');
});

it('adds the log context of a contextual validation exception', function (): void {
    $validator = validator(['email' => 'nope'], ['email' => 'email']);

    expect($validator)->toBeInstanceOf(ContextualValidator::class);

    $validator->withLogContext(['source' => 'test']);
    $exception = new ContextualValidationException($validator);

    expect(exceptionContextFor($exception))->toHaveKey('validation_context', ['source' => 'test']);
});

it('leaves the context of other exceptions alone', function (): void {
    expect(exceptionContextFor(new RuntimeException('boom')))->not->toHaveKey('validation_summary');
});

it('warns when retry_after does not exceed the longest Horizon timeout', function (): void {
    config(['queue.connections.redis.retry_after' => 10]);
    Log::spy();

    event(new WorkerStarting('redis', 'default', new WorkerOptions));

    Log::shouldHaveReceived('warning')->once()->withArgs(
        static fn (string $message): bool => str_contains($message, 'retry_after 10'),
    );
});

it('trusts proxies only when TRUSTED_PROXIES is set', function (?string $trusted, bool $expected_secure): void {
    TrustProxies::flushState();
    Route::middleware('web')->get('/__scheme-probe', fn () => response()->json(['secure' => request()->isSecure()]));
    config()->set('app.trusted_proxies', $trusted);

    (new ApplicationIntegrationServiceProvider(app()))->boot();

    $response = test()->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
        ->get('http://laraplate.local/__scheme-probe', ['X-Forwarded-Proto' => 'https']);

    expect($response->json('secure'))->toBe($expected_secure);
})->with([
    'unset keeps the default' => [null, false],
    'empty keeps the default' => ['', false],
    'set trusts the proxy' => ['10.0.0.1', true],
]);

it('gets impersonation from package discovery', function (): void {
    expect(app()->getProviders(ImpersonateServiceProvider::class))->not->toBeEmpty()
        ->and(file_get_contents(base_path('bootstrap/providers.php')))->not->toContain('ImpersonateServiceProvider');
});
