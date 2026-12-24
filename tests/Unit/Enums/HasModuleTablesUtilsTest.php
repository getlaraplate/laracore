<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Support\Str;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Template;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

afterEach(function (): void {
    Container::getInstance()->forgetInstance(IModuleNamespaceResolver::class);
});

it('finds the model of a table under the root of the module that owns the enum', function (): void {
    // The enum's module is called Blog here, and its root is wherever the enum really lives:
    // the class can only be found through the root, never by spelling the module name.
    $root = Str::before(CoreTables::class, '\\Enums\\');
    Container::getInstance()->instance(IModuleNamespaceResolver::class, new FakeModuleNamespaceResolver(['Blog' => $root]));

    expect(CoreTables::getModelClassName(CoreTables::Templates))->toBe(Template::class);
});
