<?php

declare(strict_types=1);

use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Support\LegacyModuleNamespace;
use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\Module as InstalledModule;

// After the rename, every module Laraplate owns declares the Laraplate root and its classes resolve back to it.

/**
 * The installed modules flagged as Laraplate's, sorted.
 *
 * @return list<string>
 */
function laraplate_owned_module_names(): array
{
    $names = array_values(array_filter(
        array_map(static fn (InstalledModule $module): string => $module->getName(), Module::all()),
        is_laraplate_owned_module(...),
    ));
    sort($names);

    return $names;
}

it('finds the eight Laraplate modules installed', function (): void {
    $expected = LegacyModuleNamespace::NAMES;
    sort($expected);

    expect(laraplate_owned_module_names())->toBe($expected);
});

it('roots every Laraplate module under Laraplate', function (): void {
    $resolver = resolve(IModuleNamespaceResolver::class);

    foreach (laraplate_owned_module_names() as $name) {
        expect($resolver->rootOf($name))->toBe(LegacyModuleNamespace::NEW_ROOT . '\\' . $name);
    }
});

it('resolves a model of every Laraplate module back to its module', function (): void {
    $resolver = resolve(IModuleNamespaceResolver::class);

    foreach (laraplate_owned_module_names() as $name) {
        $files = glob(module_path($name, 'app/Models/*.php')) ?: [];
        sort($files);

        expect($files)->not->toBeEmpty();

        $class = $resolver->classIn($name, 'Models\\' . basename($files[0], '.php'));

        expect($class)->toStartWith(LegacyModuleNamespace::NEW_ROOT . '\\' . $name . '\\Models\\')
            ->and(class_exists($class))->toBeTrue()
            ->and(class_module($class))->toBe($name);
    }
});
