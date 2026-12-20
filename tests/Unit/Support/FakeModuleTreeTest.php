<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;
use Nwidart\Modules\Contracts\RepositoryInterface;

/*
 * The test helper that installs a throwaway module tree reads what it replaces before it replaces anything, and
 * gives the originals back.
 */

it('captures the bindings it replaces before replacing any of them, and puts the originals back', function (): void {
    $container = new Container();
    $repository = Mockery::mock(RepositoryInterface::class);
    $files = new Filesystem();
    $seen = [];
    $container->instance('modules', $repository);
    $container->instance('files', $files);
    $container->bind(IModuleNamespaceResolver::class, static function (Container $container) use (&$seen): IModuleNamespaceResolver {
        $seen[] = $container->make('modules');

        return new FakeModuleNamespaceResolver(['Core' => 'Laraplate\\Core']);
    });

    $tree = new FakeModuleTree($container)->module('Blog', 'Blog', 'Acme\\Blog')->install();
    $installedRepository = $container->make('modules');
    $installedResolver = $container->make(IModuleNamespaceResolver::class);
    $tree->cleanUp();

    expect($seen)->not->toBeEmpty()
        ->and($seen)->each->toBe($repository)
        ->and($installedRepository)->not->toBe($repository)
        ->and($installedResolver->rootOf('Blog'))->toBe('Acme\\Blog')
        ->and($installedResolver->rootOf('Core'))->toBe('Laraplate\\Core')
        ->and($container->make('modules'))->toBe($repository)
        ->and($container->make('files'))->toBe($files)
        ->and($container->make(IModuleNamespaceResolver::class)->rootOf('Blog'))->toBe('Modules\\Blog');
});
