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

it('masks the credentials of the message', function (array $configuration, string $message, string $masked): void {
    foreach ($configuration as $key => $value) {
        config()->set($key, $value);
    }

    Cache::shouldReceive('get')->andThrow(new RuntimeException($message));

    expect(ModuleDatabaseActivator::checkModulesTable())->toBeFalse();

    Event::assertDispatched(ModuleActivatorFellBack::class, static fn (ModuleActivatorFellBack $event): bool => $event->message === $masked);
    Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $line): bool => str_ends_with($line, RuntimeException::class . ': ' . $masked));
})->with([
    'a configured password that holds another one, masked whole' => [
        ['database.connections.mysql.password' => 'S3cr3t', 'database.connections.pgsql.password' => 'S3cr3t!pw'],
        'auth failed with S3cr3t!pw',
        'auth failed with ***',
    ],
    'the password pairs of a DSN, configured or not' => [
        [],
        'could not connect to pgsql:host=db;dbname=app;user=bob;password=hunter2 or DATABASE=app;UID=db2inst1;PWD=db2-pw',
        'could not connect to pgsql:host=db;dbname=app;user=bob;password=*** or DATABASE=app;UID=db2inst1;PWD=***',
    ],
    'the nested Redis passwords' => [
        ['database.redis.options.parameters.password' => 'nested-redis-pw', 'database.redis.clusters.default.0.password' => 'cluster-pw'],
        'NOAUTH nested-redis-pw cluster-pw',
        'NOAUTH *** ***',
    ],
    'URL user information with an unencoded slash' => [
        [],
        'Connection refused [redis://user:ab/cd@cache.internal:6379]',
        'Connection refused [redis://***@cache.internal:6379]',
    ],
    'URL user information with an unencoded at sign' => [
        [],
        'Connection refused for mysql://user:p@ss@db.internal/app',
        'Connection refused for mysql://***@db.internal/app',
    ],
    'an ODBC braced DSN value that holds a semicolon' => [
        [],
        'SQLSTATE[08001] DATABASE=app;UID=db2inst1;PWD={p;w}};x};HOSTNAME=db',
        'SQLSTATE[08001] DATABASE=app;UID=db2inst1;PWD=***;HOSTNAME=db',
    ],
    'quoted DSN values that hold a space or a semicolon' => [
        [],
        "conninfo host=db password='abc def' user=bob and Password=\"x;y z\" end",
        'conninfo host=db password=*** user=bob and Password=*** end',
    ],
    'a braced or quoted DSN value left open, masked to the end' => [
        [],
        "first PWD={p;w and then password='rest of it",
        'first PWD=***',
    ],
    'a DSN key with a prefix joined by an underscore' => [
        [],
        'db_password=leak1;DB_PWD=leak2;user-password=leak3',
        'db_password=***;DB_PWD=***;user-password=***',
    ],
    'a DSN pair with blanks around the equals sign' => [
        [],
        'password = leak4; pwd= leak5',
        'password=***; pwd=***',
    ],
    'URL user information with a raw space' => [
        [],
        'Connection refused for mysql://u:p w@db.internal/app',
        'Connection refused for mysql://***@db.internal/app',
    ],
    'URL user information with a raw space and a slash' => [
        [],
        'Connection refused for mysql://u:p /w@db.internal/app',
        'Connection refused for mysql://***@db.internal/app',
    ],
    'two URLs with user information on one line, masked apart' => [
        [],
        'tried redis://a:b c@h1:6379 and then redis://d:e@h2:6379',
        'tried redis://***@h1:6379 and then redis://***@h2:6379',
    ],
    'a URL without user information keeps its host' => [
        [],
        'Connection refused [tcp://127.0.0.1:6379]',
        'Connection refused [tcp://127.0.0.1:6379]',
    ],
]);
