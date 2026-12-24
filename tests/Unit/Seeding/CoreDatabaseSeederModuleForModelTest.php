<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

beforeEach(function (): void {
    Container::getInstance()->instance(IModuleNamespaceResolver::class, new FakeModuleNamespaceResolver(['Blog' => 'Acme\\Blog']));
    $this->moduleForModel = static fn (string $model_class): string => new ReflectionMethod(CoreDatabaseSeeder::class, 'moduleForModel')
        ->invoke(new ReflectionClass(CoreDatabaseSeeder::class)->newInstanceWithoutConstructor(), $model_class);
});

afterEach(function (): void {
    Container::getInstance()->forgetInstance(IModuleNamespaceResolver::class);
});

it('attributes a model to the module whose root holds it', function (): void {
    expect(($this->moduleForModel)('Acme\\Blog\\Models\\Post'))->toBe('Blog');
});

it('attributes a model outside every module to Core', function (): void {
    expect(($this->moduleForModel)('App\\Models\\User'))->toBe('Core');
});
