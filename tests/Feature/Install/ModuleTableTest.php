<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\ProcessResult;
use Laraplate\Core\Models\Module;
use Laraplate\Core\Tests\Stubs\Install\FakeModuleDependencies;
use Laraplate\Core\Tests\Stubs\Install\FakePlatformFacts;
use Laraplate\Core\Tests\Stubs\Install\FakeProcessRunner;
use Laraplate\Core\Tests\Support\InstallSandbox;

/*
 * Once the modules table exists the multi activator reads it instead of modules_statuses.json. The module choice of
 * laraplate:install must hold there too: on the first migration, which creates the table, and on a later run that
 * adds a module, whose migrations must run.
 */

beforeEach(function (): void {
    $this->sandbox = InstallSandbox::create();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->sandbox->write('bootstrap/app.php', "<?php\n\n\$middleware->throttleWithRedis();\n\$middleware->web(append: ['auth.session']);\n");
    // CMS and MES are installed; the application has a module of its own, Blog, disabled in its statuses file.
    $this->sandbox->write('Modules/Cms/composer.json', '{"name":"getlaraplate/laracms"}');
    $this->sandbox->write('Modules/Cms/module.json', '{"name":"CMS"}');
    $this->sandbox->write('Modules/Mes/composer.json', '{"name":"getlaraplate/larames"}');
    $this->sandbox->write('Modules/Mes/module.json', '{"name":"MES"}');
    $this->sandbox->write('Modules/Blog/module.json', '{"name":"Blog"}');
    $this->sandbox->write('modules_statuses.json', "{\n    \"Blog\": false\n}");

    $this->runner = new FakeProcessRunner(answers: ['route:list' => new ProcessResult(0, '[]')]);
    $this->app->instance(PlatformFacts::class, new FakePlatformFacts(installedPackages: ['getlaraplate/laracore', 'getlaraplate/laracms', 'getlaraplate/larames']));
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new FakeModuleDependencies());

    $this->statusesCache = static fn () => Cache::store(config('modules.cache.driver'));
    $this->cacheKey = (string) config('modules.activators.database.cache-key', 'modules_db_activator_statuses');
    $this->active = static fn (): array => Module::query()->orderBy('name')->pluck('is_active', 'name')->map(static fn (mixed $active): bool => (bool) $active)->all();

    /** @var Migration $migration */
    $migration = require dirname(__DIR__, 3) . '/database/migrations/2026_10_19_000000_create_modules_table.php';
    $this->modulesMigration = $migration;
    // The rows the host modules get on the first read of the activator.
    ModuleDatabaseActivator::syncModules();
});

afterEach(function (): void {
    $this->sandbox->destroy();
});

it('writes the chosen statuses into the modules table the first migration creates', function (): void {
    $this->modulesMigration->down();
    $this->runner->answers['migrate:status'] = new ProcessResult(1);
    $created = false;
    $this->runner->beforeRun = function (array $command) use (&$created): void {
        if (in_array('migrate', $command, true)) {
            $this->modulesMigration->up();
            $created = true;
        }
    };

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/laracms', '--migrate' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Set in the modules table: Core on, CMS on, MES off, Blog off')
        ->assertSuccessful();

    expect($created)->toBeTrue()
        ->and(($this->active)())->toBe(['Blog' => false, 'CMS' => true, 'Core' => true, 'MES' => false]);
});

it('shows the change to an existing statuses file', function (): void {
    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/laracms', '--no-interaction' => true])
        ->expectsOutputToContain('+++ b/modules_statuses.json')
        ->expectsOutputToContain('+    "CMS": true')
        ->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->sandbox->path('modules_statuses.json')), true))->toBe(['Blog' => false, 'Core' => true, 'CMS' => true]);
});

it('enables an added module in the modules table before the child processes run, and flushes the cached statuses', function (): void {
    Module::query()->whereIn('name', ['CMS', 'MES', 'Blog'])->delete();
    Module::query()->forceCreate(['name' => 'CMS', 'is_active' => true]);
    Module::query()->forceCreate(['name' => 'MES', 'is_active' => false]);
    $this->sandbox->write('modules_statuses.json', "{\n    \"Blog\": false,\n    \"Core\": true,\n    \"CMS\": true\n}");
    ($this->statusesCache)()->put($this->cacheKey, ['Core', 'CMS'], 3600);
    $seen = null;
    $this->runner->beforeRun = function (array $command) use (&$seen): void {
        if ($seen === null && in_array('config:clear', $command, true)) {
            $seen = ['MES' => Module::query()->where('name', 'MES')->value('is_active'), 'cached' => ($this->statusesCache)()->has($this->cacheKey)];
        }
    };

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/larames', '--migrate' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Set in the modules table: MES on, Blog off')
        ->assertSuccessful();

    expect($seen)->toBe(['MES' => true, 'cached' => false])
        ->and(($this->active)())->toMatchArray(['Blog' => false, 'CMS' => true, 'Core' => true, 'MES' => true])
        ->and(json_decode((string) file_get_contents($this->sandbox->path('modules_statuses.json')), true))->toBe(['Blog' => false, 'Core' => true, 'CMS' => true, 'MES' => true]);
});

it('keeps every live row on a later run: an application module, a module switched on or off since', function (): void {
    // Since the first install the application made Wiki with module:make, enabled Blog with module:enable and
    // disabled CMS in the backoffice. Each went only to the table: the statuses file still holds the first choice.
    $this->sandbox->write('Modules/Wiki/module.json', '{"name":"Wiki"}');
    Module::query()->whereIn('name', ['CMS', 'MES', 'Blog', 'Wiki'])->delete();
    Module::query()->forceCreate(['name' => 'CMS', 'is_active' => false]);
    Module::query()->forceCreate(['name' => 'MES', 'is_active' => false]);
    Module::query()->forceCreate(['name' => 'Blog', 'is_active' => true]);
    Module::query()->forceCreate(['name' => 'Wiki', 'is_active' => true]);
    $this->sandbox->write('modules_statuses.json', "{\n    \"Blog\": false,\n    \"Core\": true,\n    \"CMS\": true\n}");
    ($this->statusesCache)()->put($this->cacheKey, ['Core', 'Blog', 'Wiki'], 3600);

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/larames', '--migrate' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Set in the modules table: MES on')
        ->doesntExpectOutputToContain('Set in the modules table: MES on,')
        ->assertSuccessful();

    expect(($this->active)())->toMatchArray(['Blog' => true, 'CMS' => false, 'Core' => true, 'MES' => true, 'Wiki' => true])
        ->and(($this->statusesCache)()->has($this->cacheKey))->toBeFalse();
});

it('turns a chosen module on again on a later run, even one disabled since', function (): void {
    Module::query()->where('name', 'CMS')->update(['is_active' => false]);

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/laracms', '--no-interaction' => true])
        ->expectsOutputToContain('Set in the modules table: CMS on')
        ->assertSuccessful();

    expect(Module::query()->where('name', 'CMS')->value('is_active'))->toBeTrue();
});

it('writes nothing into the modules table under pretend', function (): void {
    $before = ($this->active)();

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/laracms', '--pretend' => true])
        ->expectsOutputToContain('Would write the module statuses into the modules table')
        ->assertSuccessful();

    expect(($this->active)())->toBe($before);
});

it('says under pretend that a module the run would require is enabled once it is installed', function (): void {
    unlink($this->sandbox->path('Modules/Mes/module.json'));
    unlink($this->sandbox->path('Modules/Mes/composer.json'));
    $this->app->instance(PlatformFacts::class, new FakePlatformFacts(installedPackages: ['getlaraplate/laracore', 'getlaraplate/laracms']));

    $this->artisan('laraplate:install', ['--modules' => 'getlaraplate/laracore,getlaraplate/larames', '--pretend' => true])
        ->expectsOutputToContain('composer require getlaraplate/larames')
        ->expectsOutputToContain('Would enable the module of getlaraplate/larames in modules_statuses.json once composer require has installed it.')
        ->doesntExpectOutputToContain('getlaraplate/larames has no module.json on disk')
        ->assertSuccessful();
});

it('seeds new rows from the statuses file when there is one', function (): void {
    $file = $this->sandbox->path('seed-statuses.json');
    file_put_contents($file, '{"Core": true, "CMS": true, "ERP": false}');
    config()->set('modules.activators.file.statuses-file', $file);
    Module::query()->where('name', '!=', 'Core')->delete();

    ModuleDatabaseActivator::syncModules();

    $active = ($this->active)();

    expect(array_keys($active))->toEqualCanonicalizing(ModuleDatabaseActivator::getAllModulesNames())
        ->and(array_keys(array_filter($active)))->toEqualCanonicalizing(['CMS', 'Core']);
});

it('makes every new row active without a statuses file', function (): void {
    config()->set('modules.activators.file.statuses-file', $this->sandbox->path('missing.json'));
    Module::query()->where('name', '!=', 'Core')->delete();

    ModuleDatabaseActivator::syncModules();

    expect(array_filter(($this->active)(), static fn (bool $active): bool => ! $active))->toBe([]);
});

it('stores statuses: the enabled rows switched on, the missing rows created, every other row kept, Core active', function (): void {
    Module::query()->where('name', 'CMS')->update(['is_active' => true]);
    Module::query()->where('name', 'MES')->update(['is_active' => false]);
    Module::query()->where('name', 'ERP')->update(['is_active' => false]);
    Module::query()->whereIn('name', ['Ghost', 'Spook'])->delete();
    ($this->statusesCache)()->put($this->cacheKey, ['stale'], 3600);

    $changed = ModuleDatabaseActivator::storeStatuses(['Core' => false, 'CMS' => false, 'ERP' => true, 'Ghost' => false], ['MES', 'Spook']);

    expect($changed)->toBe(['Ghost' => false, 'MES' => true, 'Spook' => true])
        ->and(($this->active)())->toMatchArray(['CMS' => true, 'Core' => true, 'ERP' => false, 'Ghost' => false, 'MES' => true, 'Spook' => true])
        ->and(($this->statusesCache)()->has($this->cacheKey))->toBeFalse();
});

it('stores nothing without the modules table', function (): void {
    Schema::drop(CoreTables::Modules->value);

    expect(ModuleDatabaseActivator::storeStatuses(['CMS' => true], ['CMS']))->toBeNull();
});
