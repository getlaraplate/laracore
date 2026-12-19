<?php

declare(strict_types=1);

use Laraplate\Core\Support\ModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\ModuleNamespaceFixture;

beforeEach(function (): void {
    $this->fixture = new ModuleNamespaceFixture();
    $this->resolver = new ModuleNamespaceResolver($this->fixture->repository());
});

afterEach(function (): void {
    $this->fixture->cleanUp();
});

it('reads the root a module declares and falls back to the configured namespace', function (): void {
    expect($this->resolver->rootOf('Blog'))->toBe('Acme\\Blog')
        ->and($this->resolver->rootOf('Inventory'))->toBe('Modules\\Inventory');
});

it('builds a class name inside a module root', function (): void {
    expect($this->resolver->classIn('Blog', 'Models\\Post'))->toBe('Acme\\Blog\\Models\\Post')
        ->and($this->resolver->classIn('Blog', '\\Models\\Post'))->toBe('Acme\\Blog\\Models\\Post');
});

it('names the module whose root is a prefix of a class', function (): void {
    expect($this->resolver->moduleOfClass('Acme\\Blog\\Models\\Post'))->toBe('Blog')
        ->and($this->resolver->moduleOfClass('Modules\\Inventory\\Models\\Item'))->toBe('Inventory')
        ->and($this->resolver->moduleOfClass('Acme\\BlogExtra\\X'))->toBeNull()
        ->and($this->resolver->moduleOfClass('App\\Models\\User'))->toBeNull();
});

it('names the module whose directory contains a path, existing or not', function (): void {
    $blog = $this->fixture->blogPath();

    expect($this->resolver->moduleOfPath($blog . '/app/Models/Post.php'))->toBe('Blog')
        ->and($this->resolver->moduleOfPath($blog . '/app/Models/NotYet.php'))->toBe('Blog')
        ->and($this->resolver->moduleOfPath($this->fixture->base . '/BlogExtra/app/X.php'))->toBe('BlogExtra')
        ->and($this->resolver->moduleOfPath($this->fixture->base . '/Blogger/X.php'))->toBeNull()
        ->and($this->resolver->moduleOfPath('/elsewhere/X.php'))->toBeNull();
});

it('reads a module composer file once per process', function (): void {
    expect($this->resolver->rootOf('Blog'))->toBe('Acme\\Blog');

    unlink($this->fixture->blogPath() . '/composer.json');

    expect($this->resolver->rootOf('Blog'))->toBe('Acme\\Blog');
});
