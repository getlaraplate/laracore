<?php

declare(strict_types=1);

use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Support\ModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\ModuleNamespaceFixture;

beforeEach(function (): void {
    $this->fixture = new ModuleNamespaceFixture();
    app()->instance(IModuleNamespaceResolver::class, new ModuleNamespaceResolver($this->fixture->repository()));
});

afterEach(function (): void {
    app()->forgetInstance(IModuleNamespaceResolver::class);
    $this->fixture->cleanUp();
});

it('answers the module of a class and App for anything else', function (): void {
    expect(class_module('Acme\\Blog\\Models\\Post'))->toBe('Blog')
        ->and(class_module('App\\Models\\User'))->toBe('App')
        ->and(class_module(new stdClass()))->toBe('App');
});

it('answers the module of a file and App for anything else', function (): void {
    expect(file_module($this->fixture->blogPath() . '/app/X.php'))->toBe('Blog')
        ->and(file_module('/elsewhere/X.php'))->toBe('App');
});

it('answers App while no namespace resolver is bound, as a log processor may ask before Core registers', function (): void {
    app()->offsetUnset(IModuleNamespaceResolver::class);

    expect(class_module('Acme\\Blog\\Models\\Post'))->toBe('App')
        ->and(file_module($this->fixture->blogPath() . '/app/X.php'))->toBe('App');
});
