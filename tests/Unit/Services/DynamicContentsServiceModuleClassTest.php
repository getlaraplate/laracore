<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;

beforeEach(function (): void {
    $this->tree = new FakeModuleTree(Container::getInstance())
        ->module('Blog', 'blog', 'Acme\\Blog')
        ->module('Inventory', 'inventory', 'Modules\\Inventory')
        ->declareClass('App\\Models\\DynamicContentsProbe')
        ->declareClass('Acme\\Blog\\Models\\DynamicContentsProbe')
        ->declareClass('Modules\\Inventory\\Models\\DynamicContentsProbe')
        ->install();
});

afterEach(function (): void {
    $this->tree->cleanUp();
});

it('maps a target class onto the module of the local class', function (string $local_class, string $target_class, string $expected): void {
    $counterpart = new ReflectionMethod(DynamicContentsService::class, 'getModuleModelClass')
        ->invoke(new DynamicContentsService(), $local_class, $target_class);

    expect($counterpart)->toBe($expected);
})->with([
    'App to App' => ['App\\Models\\Entity', 'App\\Models\\DynamicContentsProbe', 'App\\Models\\DynamicContentsProbe'],
    'App to Blog' => ['App\\Models\\Entity', 'Acme\\Blog\\Models\\DynamicContentsProbe', 'App\\Models\\DynamicContentsProbe'],
    'App to Inventory' => ['App\\Models\\Entity', 'Modules\\Inventory\\Models\\DynamicContentsProbe', 'App\\Models\\DynamicContentsProbe'],
    'Blog to App' => ['Acme\\Blog\\Models\\Entity', 'App\\Models\\DynamicContentsProbe', 'Acme\\Blog\\Models\\DynamicContentsProbe'],
    'Blog to Blog' => ['Acme\\Blog\\Models\\Entity', 'Acme\\Blog\\Models\\DynamicContentsProbe', 'Acme\\Blog\\Models\\DynamicContentsProbe'],
    'Blog to Inventory' => ['Acme\\Blog\\Models\\Entity', 'Modules\\Inventory\\Models\\DynamicContentsProbe', 'Acme\\Blog\\Models\\DynamicContentsProbe'],
    'Inventory to App' => ['Modules\\Inventory\\Models\\Entity', 'App\\Models\\DynamicContentsProbe', 'Modules\\Inventory\\Models\\DynamicContentsProbe'],
    'Inventory to Blog' => ['Modules\\Inventory\\Models\\Entity', 'Acme\\Blog\\Models\\DynamicContentsProbe', 'Modules\\Inventory\\Models\\DynamicContentsProbe'],
    'Inventory to Inventory' => ['Modules\\Inventory\\Models\\Entity', 'Modules\\Inventory\\Models\\DynamicContentsProbe', 'Modules\\Inventory\\Models\\DynamicContentsProbe'],
]);

it('refuses a counterpart class that does not exist', function (): void {
    $lookup = new ReflectionMethod(DynamicContentsService::class, 'getModuleModelClass');

    expect(fn (): mixed => $lookup->invoke(new DynamicContentsService(), 'Acme\\Blog\\Models\\Entity', 'Modules\\Inventory\\Models\\Missing'))
        ->toThrow(UnexpectedValueException::class, 'Target class not found: Acme\\Blog\\Models\\Missing');
});
