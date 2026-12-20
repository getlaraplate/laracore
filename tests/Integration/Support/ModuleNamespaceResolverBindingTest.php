<?php

declare(strict_types=1);

use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Models\User as CoreUser;
use Laraplate\Core\Support\ModuleNamespaceResolver;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

/*
 * The resolver as the application has it: bound once in the container, reading the modules really installed, and
 * told by Nwidart's module events to forget what it memoised.
 */

it('is bound in the container as one shared instance that reads the roots of the installed modules', function (): void {
    $resolver = app(IModuleNamespaceResolver::class);

    expect($resolver)->toBeInstanceOf(ModuleNamespaceResolver::class)
        ->and(app(IModuleNamespaceResolver::class))->toBe($resolver)
        ->and($resolver->rootOf('Core'))->toBe('Laraplate\\Core')
        ->and($resolver->moduleOfClass(CoreUser::class))->toBe('Core')
        ->and($resolver->moduleOfPath(dirname(__DIR__, 3) . '/app/Models/User.php'))->toBe('Core');
});

it('reads the root Core declares in its own composer file', function (): void {
    $resolver = new ModuleNamespaceResolver(app(RepositoryInterface::class));

    expect($resolver->rootOf('Core'))->toBe('Laraplate\\Core')
        ->and($resolver->rootOf('core'))->toBe('Laraplate\\Core')
        ->and($resolver->classIn('Core', 'Models\\User'))->toBe(CoreUser::class);
});

it('forgets its memos when a module is created or deleted', function (string $event): void {
    $resolver = app(IModuleNamespaceResolver::class);
    $resolver->rootOf('Core');
    $roots = new ReflectionProperty(ModuleNamespaceResolver::class, 'roots');

    expect($roots->getValue($resolver))->not->toBe([]);

    event($event, [Mockery::mock(Module::class)]);

    expect($roots->getValue($resolver))->toBe([]);
})->with([
    'created' => ['modules.blog.created'],
    'deleted' => ['modules.blog.deleted'],
]);
