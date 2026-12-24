<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Filament\FilamentTraitResolver;
use Laraplate\Core\Filament\Utils\HasForm as CoreHasForm;
use Laraplate\Core\Filament\Utils\HasRecords as CoreHasRecords;
use Laraplate\Core\Filament\Utils\HasTable as CoreHasTable;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Tests\Stubs\DynamicEntities\DynamicContentStubModel;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

beforeEach(function (): void {
    Container::getInstance()->instance(IModuleNamespaceResolver::class, new FakeModuleNamespaceResolver(['WithoutTraits' => 'Modules\\WithoutTraits']));
});

afterEach(function (): void {
    Container::getInstance()->forgetInstance(IModuleNamespaceResolver::class);
});

it('resolves Core traits for App namespaces', function (): void {
    expect(FilamentTraitResolver::resolve('App\\Filament\\Resources\\Users\\Tables\\UsersTable', 'HasTable'))
        ->toBe(CoreHasTable::class)
        ->and(FilamentTraitResolver::resolve('App\\Filament\\Resources\\Users\\Schemas\\UserForm', 'HasForm'))
        ->toBe(CoreHasForm::class)
        ->and(FilamentTraitResolver::resolve('App\\Filament\\Resources\\Users\\Pages\\ListUsers', 'HasRecords'))
        ->toBe(CoreHasRecords::class);
});

it('falls back to Core traits for a module that defines none of its own', function (): void {
    expect(FilamentTraitResolver::moduleFromFqn('Modules\\WithoutTraits\\Filament\\Resources\\Things\\Tables\\ThingsTable'))->toBe('WithoutTraits');

    expect(FilamentTraitResolver::resolve('Modules\\WithoutTraits\\Filament\\Resources\\Things\\Tables\\ThingsTable', 'HasTable'))
        ->toBe(CoreHasTable::class)
        ->and(FilamentTraitResolver::resolve('Modules\\WithoutTraits\\Filament\\Resources\\Things\\Pages\\ListThings', 'HasRecords'))
        ->toBe(CoreHasRecords::class)
        ->and(FilamentTraitResolver::resolve('Modules\\WithoutTraits\\Filament\\Resources\\Things\\Schemas\\ThingForm', 'HasForm'))
        ->toBe(CoreHasForm::class);
});

it('lists HasForm-owned columns only for HasDynamicContents models', function (): void {
    expect(FilamentTraitResolver::formColumnsOwnedByHasForm(DynamicContentStubModel::class))
        ->toBe(['entity_id', 'presettable_id'])
        ->and(FilamentTraitResolver::formColumnsOwnedByHasForm(Setting::class))
        ->toBe([]);
});

it('lists HasTable strip columns including timestamp and validity grezzi', function (): void {
    expect(FilamentTraitResolver::tableColumnsOwnedByHasTable(Setting::class))
        ->toContain('created_at', 'updated_at', 'deleted_at', 'valid_from', 'valid_to');
});

it('lists computed attributes that must never reach filament form state', function (): void {
    expect(FilamentTraitResolver::computedAttributesNeverInForms(DynamicContentStubModel::class))
        ->toContain('statistics', 'is_locked', 'is_deleted');
});
