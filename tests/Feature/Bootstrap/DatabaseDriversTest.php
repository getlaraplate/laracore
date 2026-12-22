<?php

declare(strict_types=1);

use Easi\DB2\DB2ServiceProvider;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Validation\ValidationServiceProvider;
use Laraplate\Core\Install\LaraplateBootstrapServiceProvider;
use Laraplate\Core\Providers\CoreServiceProvider;
use Laraplate\Core\Tests\Stubs\Database\OwnPresenceVerifier;
use Nwidart\Modules\LaravelModulesServiceProvider;
use Yajra\Oci8\Oci8ServiceProvider;
use Yajra\Oci8\Oci8ValidationServiceProvider;
use Yajra\Oci8\Validation\Oci8DatabasePresenceVerifier;

/*
 * The oci8 and Db2 providers are kept out of package discovery and registered by Core, each only when its extension is
 * loaded, and before the module repository, whose activator opens the default connection while it registers.
 */

/**
 * An application double whose extension check answers `$loaded` for every extension.
 */
function database_drivers_application(bool $loaded, bool $db2Registered = false, bool $oci8ValidationRegistered = false): Application&Mockery\MockInterface
{
    $app = Mockery::mock(Application::class);
    $app->shouldReceive('bound')->with(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING)->andReturnTrue();
    $app->shouldReceive('make')->with(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING)->andReturn(static fn (string $extension): bool => $loaded);
    $app->shouldReceive('getProviders')->with(DB2ServiceProvider::class)->andReturn($db2Registered ? [new stdClass] : []);
    $app->shouldReceive('getProviders')->with(Oci8ValidationServiceProvider::class)->andReturn($oci8ValidationRegistered ? [new stdClass] : []);

    return $app;
}

/**
 * Binds an extension check that records each extension asked and answers that none is loaded.
 *
 * @return ArrayObject<int, string>
 */
function record_extension_checks(): ArrayObject
{
    $asked = new ArrayObject;

    app()->instance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static function (string $extension) use ($asked): bool {
        $asked[] = $extension;

        return false;
    });

    return $asked;
}

it('registers no driver when the extensions are missing', function (): void {
    $app = database_drivers_application(loaded: false);
    $app->shouldNotReceive('register');

    LaraplateBootstrapServiceProvider::registerDatabaseDrivers($app);
});

it('registers each driver whose extension is loaded', function (): void {
    $app = database_drivers_application(loaded: true);
    $app->shouldReceive('register')->once()->with(Oci8ServiceProvider::class);
    $app->shouldReceive('register')->once()->with(Oci8ValidationServiceProvider::class);
    $app->shouldReceive('extend')->once()->with('validation.presence', Mockery::type(Closure::class));
    $app->shouldReceive('register')->once()->with(DB2ServiceProvider::class, false);

    LaraplateBootstrapServiceProvider::registerDatabaseDrivers($app);
});

it('registers the Db2 provider again once Core configuration is merged', function (bool $registered): void {
    $app = database_drivers_application(loaded: true, db2Registered: $registered, oci8ValidationRegistered: true);
    $app->shouldReceive('register')->once()->with(Oci8ServiceProvider::class);
    $app->shouldNotReceive('register')->with(Oci8ValidationServiceProvider::class);
    $app->shouldNotReceive('extend');
    $app->shouldReceive('register')->once()->with(DB2ServiceProvider::class, $registered);

    LaraplateBootstrapServiceProvider::registerDatabaseDrivers($app, afterCoreConfiguration: true);
})->with(['registered early' => [true], 'not registered yet' => [false]]);

it('keeps the Oracle presence verifier whenever Illuminate validation provider registers', function (bool $illuminateFirst): void {
    $resolvers = new ReflectionProperty(Connection::class, 'resolvers');
    $originalResolvers = $resolvers->getValue();
    app()->instance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static fn (string $extension): bool => $extension === 'oci8');

    try {
        if ($illuminateFirst) {
            app()->register(ValidationServiceProvider::class, true);
            app('validator');
        }

        LaraplateBootstrapServiceProvider::registerDatabaseDrivers(app());

        if (! $illuminateFirst) {
            // What the deferred provider does the first time `validator` is resolved.
            app()->register(ValidationServiceProvider::class, true);
        }

        expect(app('validation.presence'))->toBeInstanceOf(Oci8DatabasePresenceVerifier::class)
            ->and(app('validator')->make([], [])->getPresenceVerifier())->toBeInstanceOf(Oci8DatabasePresenceVerifier::class);
    } finally {
        $resolvers->setValue(null, $originalResolvers);
        app()->forgetInstance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING);
    }
})->with(['Illuminate provider after the drivers' => [false], 'Illuminate provider before the drivers' => [true]]);

it('keeps a presence verifier the application binds itself', function (): void {
    $resolvers = new ReflectionProperty(Connection::class, 'resolvers');
    $originalResolvers = $resolvers->getValue();
    app()->instance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static fn (string $extension): bool => $extension === 'oci8');
    $own = new OwnPresenceVerifier(app('db'));

    try {
        LaraplateBootstrapServiceProvider::registerDatabaseDrivers(app());
        app()->singleton('validation.presence', static fn (): OwnPresenceVerifier => $own);

        expect(app('validation.presence'))->toBe($own);
    } finally {
        $resolvers->setValue(null, $originalResolvers);
        app()->forgetInstance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING);
    }
});

it('registers the drivers from the bootstrap provider', function (): void {
    $asked = record_extension_checks();

    new LaraplateBootstrapServiceProvider(app())->register();

    expect($asked->getArrayCopy())->toBe(['oci8', 'pdo_odbc']);
});

it('registers the drivers again from Core once its configuration is merged', function (): void {
    $asked = record_extension_checks();

    app()->getProvider(CoreServiceProvider::class)->registerDatabaseDrivers();

    expect($asked->getArrayCopy())->toBe(['oci8', 'pdo_odbc']);
});

it('registers the Db2 provider before the module repository', function (): void {
    $loaded = array_keys(app()->getLoadedProviders());

    expect(array_search(DB2ServiceProvider::class, $loaded, true))->toBeInt()
        ->toBeLessThan(array_search(LaravelModulesServiceProvider::class, $loaded, true));
})->skip(! extension_loaded('pdo_odbc'), 'Core registers the Db2 provider only when pdo_odbc is loaded; the Db2 workflow loads it.')->group('db2');
