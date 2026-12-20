<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Container\Container;
use Laraplate\Core\LegacyNamespaceProbe\ContainerProbe;
use Laraplate\Core\LegacyNamespaceProbe\Probe;
use Laraplate\Core\LegacyNamespaceProbe\ProbeBehaviour;
use Laraplate\Core\LegacyNamespaceProbe\ProbeContract;
use Laraplate\Core\LegacyNamespaceProbe\ProbeKind;
use Laraplate\Core\Support\LegacyClassAutoloader;
use Laraplate\Core\Support\LegacyModuleNamespace;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;
use Laraplate\Shop\LegacyNamespaceProbe\Probe as ShopProbe;

/**
 * Core is Laraplate's and under its new root; Shop is an application module of the same name under the old root.
 */
function legacy_class_autoloader_under_test(): LegacyClassAutoloader
{
    return LegacyClassAutoloader::using(new LegacyModuleNamespace(new FakeModuleNamespaceResolver([
        'Core' => 'Laraplate\\Core',
        'Shop' => 'Modules\\Shop',
    ])));
}

/**
 * The legacy loaders currently on the autoload stack.
 *
 * @return list<LegacyClassAutoloader>
 */
function registered_legacy_class_autoloaders(): array
{
    $loaders = [];

    foreach (spl_autoload_functions() as $loader) {
        if (is_array($loader) && $loader[0] instanceof LegacyClassAutoloader) {
            $loaders[] = $loader[0];
        }
    }

    return $loaders;
}

beforeEach(function (): void {
    $this->previousLegacyLoaders = registered_legacy_class_autoloaders();
});

afterEach(function (): void {
    foreach (registered_legacy_class_autoloaders() as $loader) {
        spl_autoload_unregister([$loader, 'load']);
    }

    foreach ($this->previousLegacyLoaders as $loader) {
        $loader->register();
    }
});

it('loads an old class name as the class under the new root', function (): void {
    legacy_class_autoloader_under_test()->register();

    expect(class_exists('Modules\\Core\\LegacyNamespaceProbe\\Probe'))->toBeTrue()
        ->and(new ReflectionClass('Modules\\Core\\LegacyNamespaceProbe\\Probe')->getName())->toBe(Probe::class);
});

it('loads old names of interfaces, traits and enums', function (): void {
    legacy_class_autoloader_under_test()->register();

    expect(interface_exists('Modules\\Core\\LegacyNamespaceProbe\\ProbeContract'))->toBeTrue()
        ->and(trait_exists('Modules\\Core\\LegacyNamespaceProbe\\ProbeBehaviour'))->toBeTrue()
        ->and(enum_exists('Modules\\Core\\LegacyNamespaceProbe\\ProbeKind'))->toBeTrue()
        ->and(new ReflectionClass('Modules\\Core\\LegacyNamespaceProbe\\ProbeContract')->getName())->toBe(ProbeContract::class)
        ->and(new ReflectionClass('Modules\\Core\\LegacyNamespaceProbe\\ProbeBehaviour')->getName())->toBe(ProbeBehaviour::class)
        ->and(constant('Modules\\Core\\LegacyNamespaceProbe\\ProbeKind::Queued'))->toBe(ProbeKind::Queued);
});

it('unserializes a value that names the old class as an instance of the new class', function (): void {
    legacy_class_autoloader_under_test()->register();

    $new = Probe::class;
    $old = 'Modules\\Core\\LegacyNamespaceProbe\\Probe';
    $payload = str_replace(
        'O:' . mb_strlen($new) . ':"' . $new . '"',
        'O:' . mb_strlen($old) . ':"' . $old . '"',
        serialize(new Probe()),
    );

    expect($payload)->toContain($old);

    $value = unserialize($payload);

    expect($value)->toBeInstanceOf(Probe::class)
        ->and($value->label)->toBe('probe');
});

it('makes no alias for an application module named like a Laraplate one', function (): void {
    legacy_class_autoloader_under_test()->register();

    expect(class_exists(ShopProbe::class))->toBeTrue()
        ->and(class_exists('Modules\\Shop\\LegacyNamespaceProbe\\Probe'))->toBeFalse();
});

it('ignores names outside the old root and old names with no new class', function (): void {
    $loader = legacy_class_autoloader_under_test();

    $loader->load('Laraplate\\Core\\LegacyNamespaceProbe\\Missing');
    $loader->load('Modules\\Core\\LegacyNamespaceProbe\\Missing');
    $loader->load('Modules\\Blog\\Models\\Post');
    $loader->load('Modules');

    expect(class_exists('Modules\\Core\\LegacyNamespaceProbe\\Missing', false))->toBeFalse()
        ->and(class_exists('Modules\\Blog\\Models\\Post', false))->toBeFalse();
});

it('keeps one legacy loader on the autoload stack however often it is registered', function (): void {
    $first = legacy_class_autoloader_under_test();
    $second = legacy_class_autoloader_under_test();

    $first->register();
    $first->register();
    $second->register();

    expect(registered_legacy_class_autoloaders())->toHaveCount(1)
        ->and(registered_legacy_class_autoloaders()[0])->toBe($second);
});

it('appends itself after the loaders already registered', function (): void {
    legacy_class_autoloader_under_test()->register();

    $loaders = spl_autoload_functions();
    $last = end($loaders);

    expect(is_array($last) && $last[0] instanceof LegacyClassAutoloader)->toBeTrue();
});

it('keeps no container reachable when it reads the namespace map through the current container', function (): void {
    $lookup = new ReflectionProperty(LegacyClassAutoloader::class, 'namespace')->getValue(LegacyClassAutoloader::throughContainer());
    $function = new ReflectionFunction($lookup);

    expect($function->getClosureThis())->toBeNull()
        ->and($function->getClosureUsedVariables())->toBe([]);
});

it('answers with the namespace map of the container current at lookup time, also after the container is rebuilt', function (): void {
    $previous = Container::getInstance();
    $loader = LegacyClassAutoloader::throughContainer();
    $old = 'Modules\\Core\\LegacyNamespaceProbe\\ContainerProbe';

    try {
        Container::setInstance(new Container());
        $loader->load($old);
        $without_map = class_exists($old, false);

        $before = new Container();
        $before->instance(LegacyModuleNamespace::class, new LegacyModuleNamespace(new FakeModuleNamespaceResolver(['Core' => 'Modules\\Core'])));
        Container::setInstance($before);
        $loader->load($old);
        $before_the_rename = class_exists($old, false);

        $after = new Container();
        $after->instance(LegacyModuleNamespace::class, new LegacyModuleNamespace(new FakeModuleNamespaceResolver(['Core' => 'Laraplate\\Core'])));
        Container::setInstance($after);
        $loader->load($old);
    } finally {
        Container::setInstance($previous);
    }

    expect($without_map)->toBeFalse()
        ->and($before_the_rename)->toBeFalse()
        ->and(class_exists($old, false))->toBeTrue()
        ->and(new ReflectionClass($old)->getName())->toBe(ContainerProbe::class);
});
