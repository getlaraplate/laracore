<?php

declare(strict_types=1);

use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Filament\Data\ModuleVersionEntry;
use Laraplate\Core\Filament\Services\ModuleVersionCatalog;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Models\Module as ModuleRecord;
use Laraplate\Core\Overrides\ListCommand;
use Laraplate\Core\Support\ComputedColumnGuard;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;
use Laraplate\Probe\Console\ProbeCommand;
use Laraplate\Probe\Models\Gadget;
use Nwidart\Modules\Contracts\ActivatorInterface;
use Symfony\Component\Console\Command\HelpCommand;

uses(UsesVendorLayoutFixture::class);

beforeEach(function (): void {
    $this->useVendorLayoutFixture();
});

it('names vendor modules from module.json when the database activator syncs', function (): void {
    expect(ModuleDatabaseActivator::getAllModulesNames())
        ->toContain('Probe', 'Core')
        ->not->toContain('laraprobe');

    ModuleRecord::query()->where('name', 'Probe')->delete();

    ModuleDatabaseActivator::syncModules();

    expect(ModuleRecord::query()->where('name', 'Probe')->value('is_active'))->toBeTrue()
        ->and(ModuleRecord::query()->where('name', 'laraprobe')->exists())->toBeFalse();
});

it('reads names without building modules when the database activator is the configured one', function (): void {
    config()->set('modules.activator', 'database');
    ModuleRecord::query()->where('name', 'Probe')->delete();
    app()->forgetInstance(ActivatorInterface::class);

    // Building a module resolves the activator: a sync that built modules would recurse here, not return.
    $activator = app(ActivatorInterface::class);

    expect($activator)->toBeInstanceOf(ModuleDatabaseActivator::class)
        ->and($activator->hasStatus('Probe', true))->toBeTrue();
});

it('lists the version of a vendor module', function (): void {
    $probe = collect(ModuleVersionCatalog::make()->entries())
        ->first(static fn (ModuleVersionEntry $entry): bool => $entry->name === 'Probe');

    expect($probe)->toBeInstanceOf(ModuleVersionEntry::class)
        ->and($probe->version)->toBe('v0.0.7')
        ->and($probe->enabled)->toBeTrue();
});

it('treats methods declared in a vendor module as Laraplate code', function (): void {
    $gadget = new Gadget;

    $label_file = (string) new ReflectionMethod($gadget, 'label')->getFileName();

    expect($label_file)->toContain('/vendor/getlaraplate/laraprobe/')
        ->and(app(IModuleNamespaceResolver::class)->moduleOfPath($label_file))->toBe('Probe')
        ->and(new ReflectionMethod($gadget, 'trashed')->getFileName())->toContain('/vendor/laravel/framework/')
        ->and(ComputedColumnGuard::isSafeMethod($gadget, 'label'))->toBeTrue()
        ->and(ComputedColumnGuard::isSafeMethod($gadget, 'trashed'))->toBeFalse();
});

it('keeps vendor module commands in the filtered list', function (): void {
    $is_internal = new ReflectionMethod(ListCommand::class, 'isInternalCommand');
    $list = new ListCommand;
    $host_root = base_path();

    expect($is_internal->invoke($list, new HelpCommand))->toBeFalse();

    // The application whose vendor folder holds the fixture, as a Composer installation holds the modules.
    app()->setBasePath($this->vendorLayoutRoot());

    try {
        $probe_is_internal = $is_internal->invoke($list, new ProbeCommand);
    } finally {
        app()->setBasePath($host_root);
    }

    expect($probe_is_internal)->toBeTrue()
        ->and(app(IModuleNamespaceResolver::class)->moduleOfPath((string) new ReflectionClass(ProbeCommand::class)->getFileName()))->toBe('Probe')
        ->and(base_path())->toBe($host_root);
});
