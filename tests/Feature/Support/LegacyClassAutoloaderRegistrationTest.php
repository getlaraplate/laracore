<?php

declare(strict_types=1);

use Laraplate\Core\Models\User as CoreUser;
use Laraplate\Core\Providers\CoreServiceProvider;
use Laraplate\Core\Support\LegacyClassAutoloader;
use Laraplate\Core\Tests\Stubs\Auth\LegacyNamedUser;

it('leaves one legacy loader on the autoload stack, the current application\'s, however many applications booted', function (): void {
    $loaders = array_values(array_filter(
        spl_autoload_functions(),
        static fn (callable $loader): bool => is_array($loader) && $loader[0] instanceof LegacyClassAutoloader,
    ));

    expect($loaders)->toHaveCount(1)
        ->and($loaders[0][0])->toBe(app(LegacyClassAutoloader::class));
});

it('registers the legacy loader before it checks a user model that extends Core\'s User by its old name', function (): void {
    $loaders = array_values(array_filter(
        spl_autoload_functions(),
        static fn (callable $loader): bool => is_array($loader) && $loader[0] instanceof LegacyClassAutoloader,
    ));

    foreach ($loaders as $loader) {
        spl_autoload_unregister($loader);
    }

    config(['auth.providers.users.model' => LegacyNamedUser::class]);

    try {
        (new CoreServiceProvider(app()))->register();
    } finally {
        app(LegacyClassAutoloader::class)->register();
    }

    expect(is_subclass_of(LegacyNamedUser::class, CoreUser::class))->toBeTrue();
});
