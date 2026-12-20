<?php

declare(strict_types=1);

use Laraplate\Core\Models\Pivot\Presettable;
use Laraplate\Core\Support\ModuleClassNames;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

/*
 * Class names derived from a module folder or from the place a Core class holds, all under the root the module
 * declares.
 */

beforeEach(function (): void {
    $this->previousAppFolder = config('modules.paths.app_folder');
    config()->set('modules.paths.app_folder', 'app/');
    $this->names = new ModuleClassNames(new FakeModuleNamespaceResolver(['Core' => 'Laraplate\\Core', 'Blog' => 'Acme\\Blog']));
});

afterEach(function (): void {
    config()->set('modules.paths.app_folder', $this->previousAppFolder);
});

it('builds the class or namespace a folder of a module holds', function (string $path, string $name, string $expected): void {
    expect($this->names->classFromPath('Blog', $path, $name))->toBe($expected);
})->with([
    'models folder' => ['app/Models', '', 'Acme\\Blog\\Models'],
    'nested folder' => ['app/Http/Controllers', '', 'Acme\\Blog\\Http\\Controllers'],
    'command in the console folder' => ['app/Console', 'ImportCommand', 'Acme\\Blog\\Console\\ImportCommand'],
    'seeder outside the app folder, studly-cased' => ['database/seeders', 'BlogDatabaseSeeder', 'Acme\\Blog\\Database\\Seeders\\BlogDatabaseSeeder'],
    'name kept as it is' => ['app/Console', 'legacy_command', 'Acme\\Blog\\Console\\legacy_command'],
    'empty and doubled separators' => ['app//View/Components/', '', 'Acme\\Blog\\View\\Components'],
    'the app folder itself' => ['app', 'Kernel', 'Acme\\Blog\\Kernel'],
    'a folder that only starts like the app folder' => ['application/Foo', '', 'Acme\\Blog\\Application\\Foo'],
    'no folder, a name' => ['', 'Kernel', 'Acme\\Blog\\Kernel'],
    'no folder, no name' => ['', '', 'Acme\\Blog\\'],
]);

it('drops the app folder the configuration names', function (): void {
    config()->set('modules.paths.app_folder', 'src/');

    expect($this->names->classFromPath('Blog', 'src/Models'))->toBe('Acme\\Blog\\Models')
        ->and($this->names->classFromPath('Blog', 'app/Models'))->toBe('Acme\\Blog\\App\\Models');

    config()->set('modules.paths.app_folder', null);

    expect($this->names->classFromPath('Blog', 'app/Models'))->toBe('Acme\\Blog\\App\\Models');
});

it('maps a Core class onto a module or the application', function (): void {
    expect($this->names->counterpartOfCoreClass('Blog', Presettable::class))->toBe('Acme\\Blog\\Models\\Pivot\\Presettable')
        ->and($this->names->counterpartOfCoreClass('App', Presettable::class))->toBe('App\\Models\\Pivot\\Presettable')
        ->and($this->names->counterpartOfCoreClass('Core', Presettable::class))->toBe(Presettable::class);
});
