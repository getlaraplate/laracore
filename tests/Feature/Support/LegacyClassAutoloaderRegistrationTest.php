<?php

declare(strict_types=1);

use Laraplate\Core\Support\LegacyClassAutoloader;

it('leaves one legacy loader on the autoload stack, the current application\'s, however many applications booted', function (): void {
    $loaders = array_values(array_filter(
        spl_autoload_functions(),
        static fn (callable $loader): bool => is_array($loader) && $loader[0] instanceof LegacyClassAutoloader,
    ));

    expect($loaders)->toHaveCount(1)
        ->and($loaders[0][0])->toBe(app(LegacyClassAutoloader::class));
});
