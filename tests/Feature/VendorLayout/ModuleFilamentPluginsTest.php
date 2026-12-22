<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Filament\Contracts\Plugin;
use Illuminate\Support\Facades\File;
use Laraplate\Core\Filament\Support\ModuleFilamentPlugins;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;
use Nwidart\Modules\Contracts\ActivatorInterface;

uses(UsesVendorLayoutFixture::class);

/**
 * @return list<string>
 */
function discoveredPluginIds(): array
{
    // Resolved after the fixture ran: the namespace resolver is rebuilt by it.
    return array_map(
        static fn (Plugin $plugin): string => $plugin->getId(),
        app(ModuleFilamentPlugins::class)->forEnabledModules(),
    );
}

/**
 * Writes the temporary application module `Blog` and makes the class loader see it.
 */
function writeBlogModule(): string
{
    $path = base_path('Modules/Blog');

    File::ensureDirectoryExists($path . '/app/Filament');
    File::put($path . '/module.json', (string) json_encode(['name' => 'Blog', 'alias' => 'blog', 'providers' => []]));
    File::put($path . '/composer.json', (string) json_encode([
        'name' => 'app/blog',
        'autoload' => ['psr-4' => ['Modules\\Blog\\' => 'app/']],
    ]));
    File::put($path . '/app/Filament/BlogPlugin.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Modules\Blog\Filament;

use Coolsam\Modules\Concerns\ModuleFilamentPlugin;
use Filament\Contracts\Plugin;
use Filament\Panel;

final class BlogPlugin implements Plugin
{
    use ModuleFilamentPlugin;

    public function getModuleName(): string
    {
        return 'Blog';
    }

    public function getId(): string
    {
        return 'blog';
    }

    public function register(Panel $panel): void {}

    public function boot(Panel $panel): void {}
}
PHP);

    foreach (spl_autoload_functions() as $loader) {
        if (is_array($loader) && $loader[0] instanceof ClassLoader) {
            $loader[0]->addPsr4('Modules\\Blog\\', $path . '/app/');
        }
    }

    return $path;
}

beforeEach(function (): void {
    // A Modules/Blog of the developer's own is never written over, nor deleted.
    $this->blogExisted = is_dir(base_path('Modules/Blog'));
});

afterEach(function (): void {
    if (! $this->blogExisted) {
        File::deleteDirectory(base_path('Modules/Blog'));
    }
});

it('returns the plugin of every enabled module', function (): void {
    $this->useVendorLayoutFixture();

    expect(discoveredPluginIds())->toContain('core', 'cms', 'crm', 'erp', 'mes', 'sao', 'shop');
});

it('finds the plugin of a vendor module named unlike its directory', function (): void {
    $this->useVendorLayoutFixture();

    expect(discoveredPluginIds())->toContain('probe');
});

it('skips the plugins of disabled modules', function (): void {
    $this->useVendorLayoutFixture();

    app(ActivatorInterface::class)->setActiveByName('Probe', false);

    expect(discoveredPluginIds())->not->toContain('probe')->toContain('core');
});

it('finds the plugin of an application module', function (): void {
    // The repository memoises its scan: the module must exist before the fixture builds a fresh one.
    expect($this->blogExisted)->toBeFalse();
    writeBlogModule();
    $this->useVendorLayoutFixture();
    app(ActivatorInterface::class)->setActiveByName('Blog', true);

    expect(discoveredPluginIds())->toContain('blog');
});
