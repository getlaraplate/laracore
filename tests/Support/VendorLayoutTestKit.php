<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use Composer\Autoload\ClassLoader;
use Filament\Contracts\Plugin;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Laraplate\Core\Filament\Support\ModuleFilamentPlugins;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Tests\Fixtures\HandleTestContext;
use Laraplate\Probe\Models\Gadget;

/**
 * What the vendor-layout tests share beside {@see UsesVendorLayoutFixture}: the temporary application module `Blog`,
 * the plugins the panel would load, and the console state the writing commands read.
 *
 * `Blog` lives in `Modules/Blog` of the application for one test. Write it before the fixture builds its module
 * repository, which memoises its scan, and remove it only when the test wrote it: a `Modules/Blog` of the developer's
 * own is never touched. PHP cannot unload a class, so a Blog class a test loaded stays declared for the process.
 */
final class VendorLayoutTestKit
{
    private const string BLOG_PREFIX = 'Modules\\Blog\\';

    /**
     * The directory of the temporary application module.
     */
    public static function blogPath(): string
    {
        return base_path('Modules/Blog');
    }

    /**
     * Writes `Blog` with a panel plugin, `blog`, and a model, `Article`, and makes the class loaders see it.
     */
    public static function writeBlogModule(): void
    {
        $path = self::blogPath();

        File::ensureDirectoryExists($path . '/app/Filament');
        File::ensureDirectoryExists($path . '/app/Models');
        File::put($path . '/module.json', (string) json_encode(['name' => 'Blog', 'alias' => 'blog', 'providers' => []]));
        File::put($path . '/composer.json', (string) json_encode([
            'name' => 'app/blog',
            'autoload' => ['psr-4' => [self::BLOG_PREFIX => 'app/']],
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
        File::put($path . '/app/Models/Article.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Modules\Blog\Models;

use Illuminate\Database\Eloquent\Model;

final class Article extends Model
{
    protected $table = 'blog_articles';

    protected $fillable = ['title'];
}
PHP);

        foreach (self::classLoaders() as $loader) {
            $loader->addPsr4(self::BLOG_PREFIX, self::blogClassDirectory());
        }
    }

    /**
     * Deletes the `Blog` a test wrote and takes its directory out of the class loaders, leaving any other directory
     * they map for the prefix.
     */
    public static function removeBlogModule(): void
    {
        File::deleteDirectory(self::blogPath());

        foreach (self::classLoaders() as $loader) {
            $directories = $loader->getPrefixesPsr4()[self::BLOG_PREFIX] ?? null;

            if ($directories !== null) {
                $loader->setPsr4(self::BLOG_PREFIX, array_values(array_diff($directories, [self::blogClassDirectory()])));
            }
        }
    }

    /**
     * The ids of the plugins the panel loads from the enabled modules. Call it after the fixture ran: the fixture
     * rebuilds the namespace resolver the discovery reads.
     *
     * @return list<string>
     */
    public static function discoveredPluginIds(): array
    {
        return array_map(
            static fn (Plugin $plugin): string => $plugin->getId(),
            app(ModuleFilamentPlugins::class)->forEnabledModules(),
        );
    }

    /**
     * The console tests of the translation commands shadow module_path() in the command namespace for the rest of
     * the process, with a path under the Core directory. Pointing their module base at the fixture makes it right again.
     */
    public static function pointConsoleModulePathsAtTheProbe(): void
    {
        HandleTestContext::$module_base = dirname(__DIR__) . '/Stubs/VendorLayout/vendor/getlaraplate/laraprobe';
    }

    /**
     * Lets the commands see the fixture model only, as the one the prompts offer.
     */
    public static function offerOnlyTheProbeModel(): void
    {
        self::pointConsoleModulePathsAtTheProbe();

        // A translation model first: it is filtered out, which leaves the options keyed, as the prompt of make:translation needs.
        HelpersCache::setModels('all', ['App\\Models\\Translations\\NoteTranslation', Gadget::class]);
        HelpersCache::setModels('active', ['App\\Models\\Translations\\NoteTranslation', Gadget::class]);
        HandleTestContext::$models_from_global_helpers = true;
    }

    /**
     * The refusal a writing command gives: it fails and says which module cannot be written to.
     */
    public static function expectRefusal(PendingCommand $command): void
    {
        $command->expectsOutputToContain('Module "Probe" is installed by Composer')->assertExitCode(1);
    }

    private static function blogClassDirectory(): string
    {
        return self::blogPath() . '/app/';
    }

    /**
     * @return list<ClassLoader>
     */
    private static function classLoaders(): array
    {
        $loaders = [];

        foreach (spl_autoload_functions() as $loader) {
            if (is_array($loader) && $loader[0] instanceof ClassLoader) {
                $loaders[] = $loader[0];
            }
        }

        return $loaders;
    }
}
