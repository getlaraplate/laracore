<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laraplate\Core\Events\ModuleActivatorFellBack;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Helpers\ModuleMultiActivator;
use Laraplate\Core\Tests\Stubs\Install\ThrowingFallbackListener;
use Laraplate\Core\Tests\Stubs\SoftDeletes\ModuleDatabaseActivatorAffinityModel;
use Nwidart\Modules\Activators\FileActivator;

/*
 * When the check of the modules table hits a database or cache error, the multi activator falls back to the statuses
 * file and the boot goes on. The fallback is said once per process: a warning and an event, never a credential.
 */

beforeEach(function (): void {
    $this->originalModel = ModuleDatabaseActivator::$MODEL_NAME;
    // The modules table lives on a connection whose server refuses connections.
    config()->set('database.connections.module_activator_affinity', [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 1,
        'database' => 'laraplate',
        'username' => 'laraplate',
        'password' => 'database-secret',
    ]);
    app('db')->purge('module_activator_affinity');
    ModuleDatabaseActivator::$MODEL_NAME = ModuleDatabaseActivatorAffinityModel::class;
    Cache::forget('modules_db_activator_checked');
    Event::fake([ModuleActivatorFellBack::class]);
    Log::spy();
});

afterEach(function (): void {
    ModuleDatabaseActivator::$MODEL_NAME = $this->originalModel;
    app('db')->purge('module_activator_affinity');
});

it('falls back on a database error with one warning and one event, however often it is asked', function (): void {
    expect(ModuleDatabaseActivator::checkModulesTable())->toBeFalse()
        ->and(ModuleDatabaseActivator::checkModulesTable())->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => str_contains($message, QueryException::class . ': ')
        && str_contains($message, 'Connection refused')
        && ! str_contains($message, 'database-secret')
        && $context === ['error' => QueryException::class]);
    Event::assertDispatchedTimes(ModuleActivatorFellBack::class, 1);
    Event::assertDispatched(ModuleActivatorFellBack::class, static fn (ModuleActivatorFellBack $event): bool => $event->exceptionClass === QueryException::class
        && str_contains($event->message, 'Connection refused'));
});

it('lets the multi activator go on with the statuses file', function (): void {
    $activator = new ModuleMultiActivator(app());

    expect($activator->hasStatus('Core', true))->toBeTrue()
        ->and(new ReflectionProperty($activator, 'activator')->getValue($activator))->toBeInstanceOf(FileActivator::class);
    Event::assertDispatchedTimes(ModuleActivatorFellBack::class, 1);
});

it('masks the database and Redis passwords and the user information of a URL', function (): void {
    config()->set('database.redis.cache.password', 'redis-secret');
    Cache::shouldReceive('get')->andThrow(new RuntimeException('WRONGPASS redis-secret database-secret for tcp://default:redis-secret@127.0.0.1:6379'));

    expect(ModuleDatabaseActivator::checkModulesTable())->toBeFalse();

    $masked = 'WRONGPASS *** *** for tcp://***@127.0.0.1:6379';
    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message): bool => str_ends_with($message, RuntimeException::class . ': ' . $masked));
    Event::assertDispatched(ModuleActivatorFellBack::class, static fn (ModuleActivatorFellBack $event): bool => $event->message === $masked);
});

it('emits the event once the application has booted, for the listeners registered while it boots', function (): void {
    $app = app();
    $booted = new ReflectionProperty($app, 'booted');
    $booted->setValue($app, false);

    try {
        expect(ModuleDatabaseActivator::checkModulesTable())->toBeFalse();
        Event::assertNotDispatched(ModuleActivatorFellBack::class);
    } finally {
        $booted->setValue($app, true);
    }

    $callbacks = new ReflectionProperty($app, 'bootedCallbacks')->getValue($app);
    end($callbacks)($app);

    Event::assertDispatchedTimes(ModuleActivatorFellBack::class, 1);
});

it('goes on when a listener of the event throws, and names only the exception class', function (): void {
    Event::swap(Event::getFacadeRoot()->dispatcher);
    Event::listen(ModuleActivatorFellBack::class, [ThrowingFallbackListener::class, 'handle']);

    expect(ModuleDatabaseActivator::checkModulesTable())->toBeFalse();

    Log::shouldHaveReceived('warning', ['A listener of ' . ModuleActivatorFellBack::class . ' failed: ' . RuntimeException::class])->once();
    Log::shouldNotHaveReceived('warning', [Mockery::on(static fn (string $message): bool => str_contains($message, 'secret-listener-detail'))]);
});
