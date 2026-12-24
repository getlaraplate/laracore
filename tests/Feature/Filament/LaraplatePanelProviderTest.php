<?php

declare(strict_types=1);

use Coolsam\Modules\Facades\FilamentModules;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Support\Assets\AssetManager;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Facades\FilamentAsset;
use Illuminate\Support\Facades\Config;
use Laraplate\Core\Filament\LaraplatePanelProvider;
use Laraplate\Core\Filament\Support\ModuleFilamentPlugins;
use Laraplate\Core\Providers\CoreServiceProvider;
use Laraplate\Core\Tests\Stubs\Filament\StubPanelProvider;
use Nwidart\Modules\Facades\Module;
use Nwidart\Modules\Module as NwidartModule;

/**
 * Registers the stock panel provider again, as a second instance, under the configuration of the test.
 */
function registerStockPanel(): void
{
    app()->register(new LaraplatePanelProvider(app()), force: true);
    forgetRegisteredPanels();
}

/**
 * A panel registers when the panel registry is resolved, and the registry of a booted test application is already
 * resolved: dropping it makes the next lookup build the registry again from every registered provider.
 */
function forgetRegisteredPanels(): void
{
    app()->forgetInstance(PanelRegistry::class);
}

/**
 * Boots the stock provider's assets into an empty asset manager, which the facade serves until the test ends.
 */
function bootStockAssets(): AssetManager
{
    $manager = new AssetManager;
    FilamentAsset::swap($manager);

    (new LaraplatePanelProvider(app()))->boot();

    return $manager;
}

/**
 * @param  list<Css|Js>  $assets
 * @return list<string>
 */
function assetIds(array $assets): array
{
    return array_map(static fn (Css|Js $asset): string => $asset->getId(), $assets);
}

it('registers no panel when disabled', function (): void {
    Config::set('laraplate.panel.enabled', false);
    Config::set('laraplate.panel.provider', StubPanelProvider::class);
    Config::set('laraplate.panel.id', 'stub-panel');

    app()->getProvider(CoreServiceProvider::class)->registerPanel();
    forgetRegisteredPanels();

    expect(app()->getProvider(StubPanelProvider::class))->toBeNull()
        ->and(Filament::getPanel('stub-panel', isStrict: false)?->getBrandName())->not->toBe('Stub');
});

it('stays out of the folder Coolsam registers every module panel from', function (): void {
    // Coolsam's ModulesServiceProvider::autoDiscoverPanels() registers every provider under the app/Providers/Filament
    // folder of each enabled module, whatever laraplate.panel says: the panel would be on with the flag off, and the
    // stock panel would be registered next to an application subclass named in laraplate.panel.provider.
    $discovered = [];

    foreach (Module::allEnabled() as $module) {
        if (! $module instanceof NwidartModule) {
            continue;
        }

        foreach (FilamentModules::globFiles($module->appPath('Providers/Filament'), '*.php') as $file) {
            $discovered[] = FilamentModules::resolveProviderClass((string) $file);
        }
    }

    $laraplate = array_values(array_filter($discovered, static fn (string $class): bool => is_a($class, LaraplatePanelProvider::class, true)));

    expect($laraplate)->toBe([]);
});

it('registers the panel Core ships in the host application', function (): void {
    expect(app()->getProvider(LaraplatePanelProvider::class))->toBeInstanceOf(LaraplatePanelProvider::class)
        ->and(Filament::getPanel('admin', isStrict: false))->not->toBeNull();
});

it('registers the panel with id and path from configuration', function (): void {
    Config::set('laraplate.panel.id', 'backoffice');
    Config::set('laraplate.panel.path', 'bo');

    registerStockPanel();

    $panel = Filament::getPanel('backoffice');

    expect($panel)->not->toBeNull()
        ->and($panel?->getPath())->toBe('bo');
});

it('makes the panel default only when configured', function (): void {
    Config::set('laraplate.panel.id', 'secondary');
    Config::set('laraplate.panel.default', false);
    $not_default = (new LaraplatePanelProvider(app()))->panel(Panel::make())->isDefault();

    Config::set('laraplate.panel.id', 'primary');
    Config::set('laraplate.panel.default', true);
    $default = (new LaraplatePanelProvider(app()))->panel(Panel::make())->isDefault();

    expect($not_default)->toBeFalse()
        ->and($default)->toBeTrue();
});

it('uses the admin guard Core defines', function (): void {
    expect(config('auth.guards.admin'))->not->toBeNull()
        ->and(Filament::getPanel('admin')?->getAuthGuard())->toBe('admin');
});

it('takes the guard from configuration', function (): void {
    Config::set('laraplate.panel.id', 'guarded');
    Config::set('laraplate.panel.guard', 'web');

    registerStockPanel();

    expect(Filament::getPanel('guarded')?->getAuthGuard())->toBe('web');
});

it('carries the Core and module plugins', function (): void {
    $ids = array_keys(Filament::getPanel('admin')?->getPlugins() ?? []);
    $module_ids = array_map(static fn (Plugin $plugin): string => $plugin->getId(), app(ModuleFilamentPlugins::class)->forEnabledModules());

    expect($module_ids)->not->toBeEmpty()
        ->and($ids)->toContain(...$module_ids)
        ->and(array_map('strval', $ids))->toContain('core-environment-indicator', 'core-browser-timezone', 'core-language-switch', 'core-content-language-switch');
});

it('registers its assets from the package', function (): void {
    Config::set('laraplate.panel.vite_theme', null);
    $assets = bootStockAssets();

    $styles = $assets->getStyles(['getlaraplate/laracore']);
    $admin_css = collect($styles)->first(static fn (Css $css): bool => $css->getId() === 'admin-css');

    expect($admin_css)->toBeInstanceOf(Css::class)
        ->and($admin_css?->isRemote())->toBeFalse()
        ->and($admin_css?->getPath())->toBe(dirname(__DIR__, 3) . '/resources/dist/admin.css')
        ->and(is_file((string) $admin_css?->getPath()))->toBeTrue()
        ->and(assetIds($styles))->not->toContain('app-css')
        ->and(assetIds($assets->getScripts(['getlaraplate/laracore'])))->toContain('sidebar-scroll', 'sidebar-accordion');
});

it('registers the application theme only when a Vite theme is configured', function (): void {
    Config::set('laraplate.panel.vite_theme', 'resources/css/app.css');
    $assets = bootStockAssets();

    expect(assetIds($assets->getStyles(['getlaraplate/laracore'])))->toContain('app-css', 'admin-css');
});

it('lets an application subclass replace the panel', function (): void {
    Config::set('laraplate.panel.provider', StubPanelProvider::class);
    Config::set('laraplate.panel.id', 'stub-panel');

    app()->getProvider(CoreServiceProvider::class)->registerPanel();
    forgetRegisteredPanels();

    expect(app()->getProvider(StubPanelProvider::class))->toBeInstanceOf(StubPanelProvider::class)
        ->and(Filament::getPanel('stub-panel')?->getBrandName())->toBe('Stub');
});

it('refuses a panel provider that is not a LaraplatePanelProvider', function (mixed $provider): void {
    Config::set('laraplate.panel.provider', $provider);

    app()->getProvider(CoreServiceProvider::class)->registerPanel();
})->with([
    'a missing class' => ['Laraplate\\Missing\\NoSuchPanelProvider'],
    'a non-string' => [42],
    'a class that is not a panel provider' => [CoreServiceProvider::class],
])->throws(InvalidArgumentException::class, 'laraplate.panel.provider');

it('does not look at the panel provider when the panel is disabled', function (): void {
    Config::set('laraplate.panel.enabled', false);
    Config::set('laraplate.panel.provider', 42);

    app()->getProvider(CoreServiceProvider::class)->registerPanel();

    expect(app()->getProvider(StubPanelProvider::class))->toBeNull();
});
