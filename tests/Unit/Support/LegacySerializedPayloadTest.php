<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Laraplate\Core\LegacyNamespaceProbe\Probe;
use Laraplate\Core\LegacyNamespaceProbe\ProbeKind;
use Laraplate\Core\LegacyNamespaceProbe\QueuedProbe;
use Laraplate\Core\Support\LegacyModuleNamespace;
use Laraplate\Core\Support\LegacySerializedPayload;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\LegacySerializedFixture;

/**
 * Core is Laraplate's and under its new root; Shop is an application module of the same name under the old root.
 */
function legacy_serialized_payload_under_test(): LegacySerializedPayload
{
    return new LegacySerializedPayload(new LegacyModuleNamespace(new FakeModuleNamespaceResolver([
        'Core' => 'Laraplate\\Core',
        'Shop' => 'Modules\\Shop',
    ])));
}

function legacy_serialized_probe(): QueuedProbe
{
    $shared = new Probe();
    $shared->label = 'shared';

    return new QueuedProbe(
        id: 42,
        token: 'tok-1',
        tags: ['a', 'b'],
        kind: ProbeKind::Queued,
        nested: $shared,
        items: [
            'same' => $shared,
            'kind' => ProbeKind::Queued,
            'scalars' => [1, -2, 2.5, true, false, null, 'Modules\\Core is a module', 'città ✓'],
            Probe::class => 'keyed by a class name',
        ],
        target: Probe::class,
        origin: 'web',
    );
}

it('forwards a payload written under the old root so that every property comes back', function (): void {
    $old = LegacySerializedFixture::asOld(serialize(legacy_serialized_probe()));

    expect(mb_substr_count($old, "\0Modules\\Core\\"))->toBe(3);

    $probe = unserialize(legacy_serialized_payload_under_test()->forward($old));

    expect($probe)->toBeInstanceOf(QueuedProbe::class)
        ->and($probe->id())->toBe(42)
        ->and($probe->token())->toBe('tok-1')
        ->and($probe->tags())->toBe(['a', 'b'])
        ->and($probe->origin())->toBe('web')
        ->and($probe->kind)->toBe(ProbeKind::Queued)
        ->and($probe->nested)->toBeInstanceOf(Probe::class)
        ->and($probe->nested?->label)->toBe('shared')
        ->and($probe->items['same'])->toBe($probe->nested)
        ->and($probe->items['kind'])->toBe(ProbeKind::Queued)
        ->and($probe->items['scalars'])->toBe([1, -2, 2.5, true, false, null, 'Modules\\Core is a module', 'città ✓'])
        ->and($probe->items[Probe::class])->toBe('keyed by a class name')
        ->and($probe->target)->toBe(Probe::class);
});

it('writes the payload the new code would have written', function (): void {
    $new = serialize(legacy_serialized_probe());

    expect(legacy_serialized_payload_under_test()->forward(LegacySerializedFixture::asOld($new)))->toBe($new);
});

it('forwards each token that names a class', function (string $old, string $new): void {
    expect(legacy_serialized_payload_under_test()->forward($old))->toBe($new);
})->with([
    'object' => ['O:39:"Modules\\Core\\LegacyNamespaceProbe\\Probe":0:{}', 'O:41:"Laraplate\\Core\\LegacyNamespaceProbe\\Probe":0:{}'],
    'custom serialized object, data kept' => ['C:24:"Modules\\Core\\Models\\User":4:{abcd}', 'C:26:"Laraplate\\Core\\Models\\User":4:{abcd}'],
    'enum case' => ['E:50:"Modules\\Core\\LegacyNamespaceProbe\\ProbeKind:Queued";', 'E:52:"Laraplate\\Core\\LegacyNamespaceProbe\\ProbeKind:Queued";'],
    'class-name string' => ['s:24:"Modules\\Core\\Models\\User";', 's:26:"Laraplate\\Core\\Models\\User";'],
    'escaped string' => ['S:24:"Modules\\5cCore\\5cModels\\5cUser";', 's:26:"Laraplate\\Core\\Models\\User";'],
    'private key of an old class' => ["O:8:\"stdClass\":1:{s:28:\"\0Modules\\Core\\Models\\User\0id\";i:1;}", "O:8:\"stdClass\":1:{s:30:\"\0Laraplate\\Core\\Models\\User\0id\";i:1;}"],
    'class-name string inside an array' => ['a:2:{i:0;s:24:"Modules\\Core\\Models\\User";i:1;R:2;}', 'a:2:{i:0;s:26:"Laraplate\\Core\\Models\\User";i:1;R:2;}'],
]);

it('keeps strings that are not a whole class name, and the protected key marker', function (string $serialized): void {
    expect(legacy_serialized_payload_under_test()->forward($serialized))->toBe($serialized);
})->with([
    'text mentioning a module' => ['s:24:"Modules\\Core is a module";'],
    'protected key' => ["O:8:\"stdClass\":1:{s:5:\"\0*\0id\";i:1;}"],
    'longer module name' => ['s:29:"Modules\\CoreExtra\\Models\\User";'],
    'old root inside another namespace' => ['s:28:"App\\Modules\\Core\\Models\\User";'],
]);

it('forwards an escaped string whose letters are escaped too', function (): void {
    $forwarded = legacy_serialized_payload_under_test()->forward('a:1:{i:0;S:24:"Modules\\5cCore\\5cModels\\5cUs\\65r";}');

    expect($forwarded)->toBe('a:1:{i:0;s:26:"Laraplate\\Core\\Models\\User";}')
        ->and(unserialize($forwarded))->toBe(['Laraplate\\Core\\Models\\User']);
});

it('leaves the names of an application module named like a Laraplate one untouched', function (): void {
    $serialized = 'a:2:{i:0;O:39:"Modules\\Shop\\LegacyNamespaceProbe\\Probe":0:{}i:1;O:39:"Modules\\Core\\LegacyNamespaceProbe\\Probe":0:{}}';

    expect(legacy_serialized_payload_under_test()->forward($serialized))
        ->toBe('a:2:{i:0;O:39:"Modules\\Shop\\LegacyNamespaceProbe\\Probe":0:{}i:1;O:41:"Laraplate\\Core\\LegacyNamespaceProbe\\Probe":0:{}}');
});

it('changes nothing while no Laraplate module has left the old root', function (): void {
    $payload = new LegacySerializedPayload(new LegacyModuleNamespace(new FakeModuleNamespaceResolver(
        array_fill_keys(LegacyModuleNamespace::NAMES, 'Modules'),
    )));
    $old = LegacySerializedFixture::asOld(serialize(legacy_serialized_probe()));

    expect($payload->forward($old))->toBe($old);
});

it('is idempotent', function (): void {
    $payload = legacy_serialized_payload_under_test();
    $once = $payload->forward(LegacySerializedFixture::asOld(serialize(legacy_serialized_probe())));

    expect($payload->forward($once))->toBe($once);
});

it('returns anything it cannot parse unchanged', function (string $garbage): void {
    expect(legacy_serialized_payload_under_test()->forward($garbage))->toBe($garbage);
})->with([
    'not serialized' => ['Modules\\Core\\Models\\User'],
    'length longer than the data' => ['s:99:"Modules\\Core\\Models\\User";'],
    'length shorter than the data' => ['O:10:"Modules\\Core\\Models\\User":0:{}'],
    'truncated object' => ['O:24:"Modules\\Core\\Models\\User":1:{s:2:"id";'],
    'unknown token' => ['X:24:"Modules\\Core\\Models\\User";'],
    'trailing bytes' => ['s:24:"Modules\\Core\\Models\\User";s:1:"x";'],
    'bad integer' => ['a:1:{i:x;s:24:"Modules\\Core\\Models\\User";}'],
    'bad escape' => ['S:24:"Modules\\zzCore\\5cModels\\5cUser";'],
    'object key that is not a string or an integer' => ['O:24:"Modules\\Core\\Models\\User":1:{b:1;i:1;}'],
    'empty' => [''],
]);
