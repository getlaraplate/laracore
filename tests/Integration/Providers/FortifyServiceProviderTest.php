<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Auth\Contracts\IAuthenticationProvider;
use Laraplate\Core\Auth\Services\AuthenticationService;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\User;
use Laraplate\Core\Providers\FortifyServiceProvider;
use Laravel\Fortify\Contracts\LoginResponse;
use Laravel\Fortify\Contracts\LogoutResponse;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Fortify;
use Spatie\Permission\PermissionRegistrar;

/**
 * An AuthenticationService whose single provider authenticates `$user` successfully.
 */
function scopeAuthService(User $user): AuthenticationService
{
    return new AuthenticationService([
        new class($user) implements IAuthenticationProvider
        {
            public function __construct(private User $user) {}

            public function canHandle(Request $request): bool
            {
                return true;
            }

            public function authenticate(Request $request): array
            {
                return ['success' => true, 'user' => $this->user, 'error' => null, 'license' => null];
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function satisfiesSecondFactor(): bool
            {
                return false;
            }

            public function getProviderName(): string
            {
                return 'test';
            }
        },
    ]);
}

beforeEach(function (): void {
    $this->provider = new FortifyServiceProvider(app());
    config([
        'fortify.home' => '/home',
        'fortify.redirects.login' => '/login-redirect',
        'fortify.redirects.logout' => '/logout-redirect',
        'fortify.redirects.register' => '/register-redirect',
    ]);
});

it('registers LogoutResponse instance', function (): void {
    $this->provider->register();

    expect(app()->bound(LogoutResponse::class))->toBeTrue();
    $response = app(LogoutResponse::class);
    expect($response)->toBeInstanceOf(LogoutResponse::class);
});

it('LogoutResponse returns no content when expectsJson', function (): void {
    $this->provider->register();

    $request = Request::create('/', 'POST');
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('X-Requested-With', 'XMLHttpRequest');

    $response = app(LogoutResponse::class)->toResponse($request);

    expect($response->getStatusCode())->toBe(204);
});

it('registers LoginResponse instance', function (): void {
    $this->provider->register();

    expect(app()->bound(LoginResponse::class))->toBeTrue();
});

it('LoginResponse returns no content when expectsJson', function (): void {
    $this->provider->register();

    $request = Request::create('/', 'POST');
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('X-Requested-With', 'XMLHttpRequest');

    $response = app(LoginResponse::class)->toResponse($request);

    expect($response->getStatusCode())->toBe(204);
});

it('LogoutResponse redirects to configured logout path when not json', function (): void {
    $this->provider->register();
    $request = Request::create('/', 'GET');

    $response = app(LogoutResponse::class)->toResponse($request);

    expect($response->getTargetUrl())->toContain('/logout-redirect');
});

it('LoginResponse redirects to configured login path when not json', function (): void {
    $this->provider->register();
    $request = Request::create('/', 'GET');

    $response = app(LoginResponse::class)->toResponse($request);

    expect($response->getTargetUrl())->toContain('/login-redirect');
});

it('registers RegisterResponse instance', function (): void {
    $this->provider->register();

    expect(app()->bound(RegisterResponse::class))->toBeTrue();
});

it('RegisterResponse returns no content when expectsJson', function (): void {
    $this->provider->register();
    $request = Request::create('/', 'POST');
    $request->headers->set('Accept', 'application/json');
    $request->headers->set('X-Requested-With', 'XMLHttpRequest');

    $response = app(RegisterResponse::class)->toResponse($request);

    expect($response->getStatusCode())->toBe(204);
});

it('RegisterResponse redirects to configured register path when not json', function (): void {
    $this->provider->register();
    $request = Request::create('/', 'GET');

    $response = app(RegisterResponse::class)->toResponse($request);

    expect($response->getTargetUrl())->toContain('/register-redirect');
});

it('registers AuthenticationService singleton', function (): void {
    $this->provider->register();

    expect(app()->bound(AuthenticationService::class))->toBeTrue();
    expect(app(AuthenticationService::class))->toBeInstanceOf(AuthenticationService::class);
});

it('boot runs without throwing', function (): void {
    $this->provider->register();
    $this->provider->boot();

    expect(true)->toBeTrue();
});

it('registers login rate limiter and builds throttle key from username and ip', function (): void {
    $this->provider->register();
    $this->provider->boot();
    config(['fortify.username' => 'email']);
    $request = Request::create('/', 'POST', ['email' => 'Tést.User@example.com']);
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    $limiter = RateLimiter::limiter('login');
    $limit = $limiter($request);
    $expected_key = Str::transliterate(Str::lower('Tést.User@example.com|127.0.0.1'));

    expect($limit)->toBeInstanceOf(Limit::class)
        ->and($limit->maxAttempts)->toBe(5)
        ->and($limit->key)->toBe($expected_key);
});

it('authenticates via authentication service and stores license id when enabled', function (): void {
    $this->provider->register();
    config(['core.auth.licenses.enabled' => true]);
    $user = User::factory()->create();
    $license = (object) ['id' => 99, 'uuid' => 'license-uuid-99'];
    $service = new AuthenticationService([
        new class($user, $license) implements IAuthenticationProvider
        {
            public function __construct(private User $user, private object $license) {}

            public function canHandle(Request $request): bool
            {
                return true;
            }

            public function authenticate(Request $request): array
            {
                return [
                    'success' => true,
                    'user' => $this->user,
                    'error' => null,
                    'license' => $this->license,
                ];
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function satisfiesSecondFactor(): bool
            {
                return false;
            }

            public function getProviderName(): string
            {
                return 'test';
            }
        },
    ]);
    app()->instance(AuthenticationService::class, $service);
    $this->provider->boot();

    $session = app('session')->driver();
    $session->start();
    $request = Request::create('/', 'POST');
    $request->setLaravelSession($session);
    $callback = Fortify::$authenticateUsingCallback;
    $result = $callback($request);

    expect($result)->toBe($user)
        ->and(session('license_id'))->toBe(99)
        ->and(session('license_uuid'))->toBe('license-uuid-99');
});

it('returns null when authentication service reports failure', function (): void {
    $this->provider->register();
    $service = new AuthenticationService([
        new class() implements IAuthenticationProvider
        {
            public function canHandle(Request $request): bool
            {
                return true;
            }

            public function authenticate(Request $request): array
            {
                return [
                    'success' => false,
                    'user' => null,
                    'error' => 'denied',
                    'license' => null,
                ];
            }

            public function isEnabled(): bool
            {
                return true;
            }

            public function satisfiesSecondFactor(): bool
            {
                return false;
            }

            public function getProviderName(): string
            {
                return 'test';
            }
        },
    ]);
    app()->instance(AuthenticationService::class, $service);
    $this->provider->boot();

    $session = app('session')->driver();
    $session->start();
    $request = Request::create('/', 'POST');
    $request->setLaravelSession($session);
    $callback = Fortify::$authenticateUsingCallback;
    $result = $callback($request);

    expect($result)->toBeNull();
});

it('allows a scoped login when the user holds a permission on the module', function (): void {
    $this->provider->register();
    $user = User::factory()->create();
    Permission::findOrCreate('default.sao_tickets.select', 'web');
    $user->givePermissionTo('default.sao_tickets.select');
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    app()->instance(AuthenticationService::class, scopeAuthService($user));
    $this->provider->boot();

    $session = app('session')->driver();
    $session->start();
    $request = Request::create('/', 'POST', ['scope' => 'sao']);
    $request->setLaravelSession($session);
    $callback = Fortify::$authenticateUsingCallback;

    expect($callback($request))->toBe($user);
});

it('denies a scoped login when the user has no permission on the module', function (): void {
    $this->provider->register();
    $user = User::factory()->create();
    // A permission on a different module must not grant access to `sao`.
    Permission::findOrCreate('default.cms_contents.select', 'web');
    $user->givePermissionTo('default.cms_contents.select');
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    app()->instance(AuthenticationService::class, scopeAuthService($user));
    $this->provider->boot();

    $session = app('session')->driver();
    $session->start();
    $request = Request::create('/', 'POST', ['scope' => 'sao']);
    $request->setLaravelSession($session);
    $callback = Fortify::$authenticateUsingCallback;

    expect(fn () => $callback($request))->toThrow(ValidationException::class);
});

it('ignores an empty scope and performs an ordinary login', function (): void {
    $this->provider->register();
    $user = User::factory()->create();
    app()->instance(AuthenticationService::class, scopeAuthService($user));
    $this->provider->boot();

    $session = app('session')->driver();
    $session->start();
    $request = Request::create('/', 'POST');
    $request->setLaravelSession($session);
    $callback = Fortify::$authenticateUsingCallback;

    expect($callback($request))->toBe($user);
});
