<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Support\LegacyModuleNamespace;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

/**
 * Core is Laraplate's and already under its new root; Shop is an application module of the same name
 * still under the old root, so its names are not Laraplate's to forward.
 */
function legacy_module_namespace_under_test(): LegacyModuleNamespace
{
    return new LegacyModuleNamespace(new FakeModuleNamespaceResolver([
        'Core' => 'Laraplate\\Core',
        'Shop' => 'Modules\\Shop',
        'Blog' => 'Acme\\Blog',
    ]));
}

it('lists the eight Laraplate module names', function (): void {
    expect(LegacyModuleNamespace::NAMES)->toBe(['Core', 'CMS', 'AI', 'ERP', 'MES', 'SAO', 'Shop', 'CRM']);
});

it('applies to a Laraplate module name only when the installed module has left the old root', function (string $module, bool $applies): void {
    expect(legacy_module_namespace_under_test()->appliesTo($module))->toBe($applies);
})->with([
    'Laraplate module under the new root' => ['Core', true],
    'application module named like a Laraplate one' => ['Shop', false],
    'Laraplate module still under the old root' => ['CMS', false],
    'application module under its own root' => ['Blog', false],
    'unknown name' => ['CoreExtra', false],
]);

it('forwards an old class name of a module it applies to', function (): void {
    $namespace = legacy_module_namespace_under_test();

    expect($namespace->forward('Modules\\Core\\Models\\User'))->toBe('Laraplate\\Core\\Models\\User')
        ->and($namespace->forward('\\Modules\\Core\\Models\\User'))->toBe('\\Laraplate\\Core\\Models\\User');
});

it('leaves values carrying PHP-serialized data unchanged in both directions', function (string $value): void {
    $namespace = legacy_module_namespace_under_test();

    expect($namespace->forward($value))->toBe($value)
        ->and($namespace->backward(str_replace('Modules', 'Laraplate', $value)))->toBe(str_replace('Modules', 'Laraplate', $value));
})->with([
    'serialized object' => ['O:24:"Modules\\Core\\Models\\User":0:{}'],
    'serialized string' => ['s:24:"Modules\\Core\\Models\\User";'],
    'serialized array holding a class name' => ['a:1:{i:0;s:24:"Modules\\Core\\Models\\User";}'],
    'serialized enum case' => ['E:31:"Modules\\Core\\Enums\\Kind:Queued";'],
    'serialized escaped string' => ['S:24:"Modules\\Core\\Models\\User";'],
    'serialized command inside a JSON queue payload' => ['{"data":{"commandName":"Modules\\\\Core\\\\Jobs\\\\Sync","command":"O:22:\\"Modules\\\\Core\\\\Jobs\\\\Sync\\":0:{}"}}'],
]);

it('forwards and backwards the quadruple backslash form of JSON nested in JSON', function (): void {
    $namespace = legacy_module_namespace_under_test();
    $old = '{"payload":"{\\"t\\":\\"Modules\\\\\\\\Core\\\\\\\\Models\\\\\\\\User\\"}"}';
    $new = '{"payload":"{\\"t\\":\\"Laraplate\\\\\\\\Core\\\\\\\\Models\\\\\\\\User\\"}"}';

    expect($namespace->forward($old))->toBe($new)
        ->and($namespace->backward($new))->toBe($old)
        ->and(json_decode((string) json_decode($namespace->forward($old), true)['payload'], true))->toBe(['t' => 'Laraplate\\Core\\Models\\User']);
});

it('leaves quadruple backslash names it does not apply to untouched', function (string $value): void {
    $namespace = legacy_module_namespace_under_test();

    expect($namespace->forward($value))->toBe($value)
        ->and($namespace->backward($value))->toBe($value);
})->with([
    'longer name sharing the prefix' => ['Modules\\\\\\\\CoreExtra\\\\\\\\X'],
    'old root nested in another namespace' => ['App\\\\\\\\Modules\\\\\\\\Core\\\\\\\\Models\\\\\\\\User'],
    'new root nested in another namespace' => ['Acme\\\\\\\\Laraplate\\\\\\\\Core\\\\\\\\X'],
    'application module named like a Laraplate one' => ['Modules\\\\\\\\Shop\\\\\\\\Models\\\\\\\\Order'],
    'quadruple then doubled separator' => ['Modules\\\\\\\\Core\\\\Models'],
    'three backslashes' => ['Modules\\\\\\Core\\\\\\Models'],
]);

it('forwards the doubled backslash form', function (): void {
    expect(legacy_module_namespace_under_test()->forward('{"t":"Modules\\\\Core\\\\Models\\\\User"}'))
        ->toBe('{"t":"Laraplate\\\\Core\\\\Models\\\\User"}');
});

it('leaves names it does not apply to untouched', function (string $value): void {
    expect(legacy_module_namespace_under_test()->forward($value))->toBe($value);
})->with([
    'application module named like a Laraplate one' => ['Modules\\Shop\\Models\\Order'],
    'longer name sharing the prefix' => ['Modules\\CoreExtra\\X'],
    'application module' => ['Modules\\Blog\\Models\\Post'],
    'application class' => ['App\\Models\\User'],
    'old root nested in another namespace' => ['App\\Modules\\Core\\Models\\User'],
    'old root nested in the doubled form' => ['App\\\\Modules\\\\Core\\\\Models\\\\User'],
    'mixed separators' => ['Modules\\\\Core\\Models\\User'],
    'module root without a class' => ['Modules\\Core'],
    'old root after a word and three backslashes, doubled form' => ['App\\\\\\Modules\\\\Core\\\\Models\\\\User'],
    'old root after a word and three backslashes, single form' => ['App\\\\\\Modules\\Core\\Models\\User'],
    'segment starting with n in a plain name' => ['Vendor\\nModules\\Core\\X'],
    'segment starting with n after an escaped backslash in JSON' => ['{"t":"Vendor\\\\nModules\\\\Core\\\\X"}'],
    'escape before the root but a single separator' => ['line\\nModules\\Core\\X'],
]);

it('forwards a name right after a JSON escape sequence, and back', function (string $escape): void {
    $namespace = legacy_module_namespace_under_test();
    $old = '{"t":"line\\' . $escape . 'Modules\\\\Core\\\\Models\\\\User"}';
    $new = '{"t":"line\\' . $escape . 'Laraplate\\\\Core\\\\Models\\\\User"}';

    expect($namespace->forward($old))->toBe($new)
        ->and($namespace->backward($new))->toBe($old)
        ->and(json_decode($namespace->forward($old), true)['t'])->toEndWith('Laraplate\\Core\\Models\\User');
})->with([
    'newline' => ['n'],
    'tab' => ['t'],
    'carriage return' => ['r'],
    'backspace' => ['b'],
    'form feed' => ['f'],
]);

it('builds its pattern once per set of modules it applies to, and follows a change of that set', function (): void {
    $roots = ['Core' => 'Laraplate\\Core', 'CMS' => 'Modules\\CMS'];
    $resolver = Mockery::mock(IModuleNamespaceResolver::class);
    $resolver->shouldReceive('rootOf')->andReturnUsing(static function (string $module) use (&$roots): string {
        return $roots[$module] ?? 'Modules\\' . $module;
    });
    $namespace = new LegacyModuleNamespace($resolver);
    $patterns = new ReflectionProperty(LegacyModuleNamespace::class, 'patterns');

    expect($namespace->forward('Modules\\Core\\A Modules\\CMS\\B'))->toBe('Laraplate\\Core\\A Modules\\CMS\\B')
        ->and($namespace->forward('Modules\\Core\\C'))->toBe('Laraplate\\Core\\C')
        ->and($patterns->getValue($namespace))->toHaveCount(1);

    $roots = ['Core' => 'Modules\\Core', 'CMS' => 'Laraplate\\CMS'];

    expect($namespace->forward('Modules\\Core\\A Modules\\CMS\\B'))->toBe('Modules\\Core\\A Laraplate\\CMS\\B')
        ->and($namespace->backward('Laraplate\\Core\\A Laraplate\\CMS\\B'))->toBe('Laraplate\\Core\\A Modules\\CMS\\B')
        ->and($patterns->getValue($namespace))->toHaveCount(3);
});

it('backward undoes forward', function (string $value): void {
    $namespace = legacy_module_namespace_under_test();

    expect($namespace->backward($namespace->forward($value)))->toBe($value);
})->with([
    ['Modules\\Core\\Models\\User'],
    ['{"t":"Modules\\\\Core\\\\Models\\\\User"}'],
    ['{"p":"{\\"t\\":\\"Modules\\\\\\\\Core\\\\\\\\Models\\\\\\\\User\\"}"}'],
    ['Modules\\Shop\\Models\\Order'],
    ['Modules\\CoreExtra\\X'],
    ['Modules\\Blog\\Models\\Post'],
    ['App\\Models\\User'],
]);

it('moves backward only the names it applies to', function (): void {
    $namespace = legacy_module_namespace_under_test();

    expect($namespace->backward('Laraplate\\Core\\Models\\User'))->toBe('Modules\\Core\\Models\\User')
        ->and($namespace->backward('Laraplate\\Shop\\Models\\Order'))->toBe('Laraplate\\Shop\\Models\\Order')
        ->and($namespace->backward('Acme\\Laraplate\\Core\\X'))->toBe('Acme\\Laraplate\\Core\\X');
});
