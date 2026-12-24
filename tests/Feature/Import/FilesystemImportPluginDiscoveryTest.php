<?php

declare(strict_types=1);

use Laraplate\Core\Import\Contracts\BulkImporterInterface;
use Laraplate\Core\Import\Support\FilesystemImportPluginDiscovery;

it('discovers only concrete implementations of the configured contract', function (): void {
    $root = dirname(__DIR__, 2) . '/Stubs/ImportPluginFixtures';

    $discovery = new FilesystemImportPluginDiscovery(
        label: 'fixture-importers',
        defaultRoot: $root,
        contract: BulkImporterInterface::class,
    );

    expect($discovery->label())->toBe('fixture-importers')
        ->and($discovery->root())->toBe($root)
        ->and($discovery->autoloadPath())->toBeNull()
        ->and($discovery->discoverImplementations())->toBe([
            Laraplate\Core\Tests\Stubs\ImportPluginFixtures\src\ConcreteFixtureImporter::class,
        ])
        ->and($discovery->discoverImplementations())->not->toContain(
            Laraplate\Core\Tests\Stubs\ImportPluginFixtures\src\AbstractFixtureImporter::class,
            Laraplate\Core\Tests\Stubs\ImportPluginFixtures\src\UnrelatedFixtureClass::class,
        );
});

it('returns no plugin details when the configured root does not exist', function (): void {
    $discovery = new FilesystemImportPluginDiscovery(
        label: 'missing-importers',
        defaultRoot: sys_get_temp_dir() . '/missing-importers-' . uniqid('', true),
    );

    expect($discovery->root())->toBeNull()
        ->and($discovery->autoloadPath())->toBeNull()
        ->and($discovery->discoverImplementations())->toBe([]);
});

it('rejects contracts outside the Core importer boundary', function (): void {
    expect(fn (): FilesystemImportPluginDiscovery => new FilesystemImportPluginDiscovery(
        label: 'invalid-importers',
        defaultRoot: sys_get_temp_dir(),
        contract: stdClass::class,
    ))->toThrow(InvalidArgumentException::class, 'must extend');
});
