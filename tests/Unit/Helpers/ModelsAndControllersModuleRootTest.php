<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;

beforeEach(function (): void {
    $this->previousModulesConfig = config('modules');
    $this->previousModels = ['active' => HelpersCache::getModels('active'), 'all' => HelpersCache::getModels('all')];
    HelpersCache::clearModels();

    config()->set('modules.paths.app_folder', 'app/');
    config()->set('modules.paths.generator.model.path', 'app/Models');
    config()->set('modules.paths.generator.controller.path', 'app/Http/Controllers');

    // The directory is named after the package, the module after module.json: the name must win.
    $this->tree = new FakeModuleTree(Container::getInstance())
        ->module('Core', 'laracore', 'Acme\\Core')
        ->classFile('Core', 'app/Models/RootProbeGadget.php', 'Acme\\Core\\Models\\RootProbeGadget', Model::class)
        ->file('Core', 'app/Http/Controllers/RootProbeGadgetController.php')
        ->install();
});

afterEach(function (): void {
    $this->tree->cleanUp();
    config()->set('modules', $this->previousModulesConfig);
    HelpersCache::clearModels();

    foreach ($this->previousModels as $key => $models) {
        if ($models !== null) {
            HelpersCache::setModels($key, $models);
        }
    }
});

it('builds model classes from the module name and the root it declares, not from its directory', function (): void {
    expect(models(false))->toBe(['Acme\\Core\\Models\\RootProbeGadget'])
        ->and(models(false, 'Core'))->toBe(['Acme\\Core\\Models\\RootProbeGadget'])
        ->and(models(false, 'laracore'))->toBe([]);
});

it('builds controller classes from the module name and the root it declares, not from its directory', function (): void {
    expect(controllers(false))->toBe(['Acme\\Core\\Http\\Controllers\\RootProbeGadgetController']);
});
