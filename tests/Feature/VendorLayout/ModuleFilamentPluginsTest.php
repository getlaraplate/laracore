<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;
use Laraplate\Core\Tests\Support\VendorLayoutTestKit;
use Nwidart\Modules\Contracts\ActivatorInterface;

uses(UsesVendorLayoutFixture::class);

beforeEach(function (): void {
    // A Modules/Blog of the developer's own is never written over, nor deleted.
    $this->blogExisted = is_dir(VendorLayoutTestKit::blogPath());
});

afterEach(function (): void {
    if (! $this->blogExisted) {
        VendorLayoutTestKit::removeBlogModule();
    }
});

it('returns the plugin of every enabled module', function (): void {
    $this->useVendorLayoutFixture();

    expect(VendorLayoutTestKit::discoveredPluginIds())->toContain('core', 'cms', 'crm', 'erp', 'mes', 'sao', 'shop');
});

it('finds the plugin of a vendor module named unlike its directory', function (): void {
    $this->useVendorLayoutFixture();

    expect(VendorLayoutTestKit::discoveredPluginIds())->toContain('probe');
});

it('skips a plugin it cannot build without arguments, and says so', function (): void {
    Log::spy();
    $this->useVendorLayoutFixture();

    expect(VendorLayoutTestKit::discoveredPluginIds())->toContain('probe', 'core');

    Log::shouldHaveReceived('warning')->withArgs(
        static fn (string $message): bool => str_contains($message, 'ProbeMadeWithArgumentsPlugin of module Probe: make()'),
    )->once();
    Log::shouldHaveReceived('warning')->withArgs(
        static fn (string $message): bool => str_contains($message, 'ProbeConstructedWithArgumentsPlugin of module Probe: __construct()'),
    )->once();
    Log::shouldHaveReceived('warning')->withArgs(
        static fn (string $message): bool => str_contains($message, 'ProbeContainerMadePlugin of module Probe: it cannot be built without arguments (Illuminate\Contracts\Container\BindingResolutionException).'),
    )->once();
});

it('skips the plugins of disabled modules', function (): void {
    $this->useVendorLayoutFixture();

    app(ActivatorInterface::class)->setActiveByName('Probe', false);

    expect(VendorLayoutTestKit::discoveredPluginIds())->not->toContain('probe')->toContain('core');
});

it('finds the plugin of an application module', function (): void {
    // The repository memoises its scan: the module must exist before the fixture builds a fresh one.
    expect($this->blogExisted)->toBeFalse();
    VendorLayoutTestKit::writeBlogModule();
    $this->useVendorLayoutFixture();
    app(ActivatorInterface::class)->setActiveByName('Blog', true);

    expect(VendorLayoutTestKit::discoveredPluginIds())->toContain('blog');
});

it('takes the application module out of the class loaders when it removes it', function (): void {
    expect($this->blogExisted)->toBeFalse();
    VendorLayoutTestKit::writeBlogModule();
    VendorLayoutTestKit::removeBlogModule();

    $directories = [];

    foreach (spl_autoload_functions() as $loader) {
        if (is_array($loader) && $loader[0] instanceof Composer\Autoload\ClassLoader) {
            $directories = [...$directories, ...($loader[0]->getPrefixesPsr4()['Modules\\Blog\\'] ?? [])];
        }
    }

    expect($directories)->not->toContain(VendorLayoutTestKit::blogPath() . '/app/')
        ->and(VendorLayoutTestKit::blogPath())->not->toBeDirectory();
});
