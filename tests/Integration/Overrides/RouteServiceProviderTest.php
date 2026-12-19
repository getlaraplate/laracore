<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Laraplate\Core\Providers\RouteServiceProvider as CoreRouteServiceProvider;

it('getPrefix returns slug of module name for Core', function (): void {
    $provider = new CoreRouteServiceProvider(app());

    $ref = new ReflectionClass($provider);
    $prop = $ref->getProperty('name');
    expect($prop->getValue($provider))->toBe('Core');

    $method = $ref->getMethod('getPrefix');
    $prefix = $method->invoke($provider);

    expect($prefix)->toBe(Str::slug('Core'));
});

it('getModuleNamespace returns namespace derived from Providers replacement', function (): void {
    $provider = new CoreRouteServiceProvider(app());

    $method = (new ReflectionClass($provider))->getMethod('getModuleNamespace');
    $namespace = $method->invoke($provider);

    expect($namespace)->toBeString();
    expect($namespace)->not->toContain('Providers');
});

it('base route service provider resolves module controller namespace', function (): void {
    $provider = new class(app()) extends Laraplate\Core\Overrides\RouteServiceProvider
    {
        protected string $name = 'AI';
    };

    $namespace = (new ReflectionClass($provider))->getMethod('getModuleNamespace')->invoke($provider);

    expect($namespace)->toBe('Laraplate\Core\Overrides');
});

it('mapApiRoutes registers default api v1 group without throwing', function (): void {
    $provider = new class(app()) extends Laraplate\Core\Overrides\RouteServiceProvider
    {
        protected string $name = 'Core';

        public function publicMapApiRoutes(): void
        {
            $this->mapApiRoutes();
        }
    };

    expect(fn () => $provider->publicMapApiRoutes())->not->toThrow(Throwable::class);
});

it('map calls both api and web route mapping without throwing', function (): void {
    $provider = new class(app()) extends Laraplate\Core\Overrides\RouteServiceProvider
    {
        protected string $name = 'Core';
    };

    expect(fn () => $provider->map())->not->toThrow(Throwable::class);
});
