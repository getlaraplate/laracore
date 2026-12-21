<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Laraplate\Core\Exceptions\ModuleNotWritableException;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Support\ModuleWriteGuard;
use Laraplate\Core\Tests\Fixtures\HandleTestContext;
use Laraplate\Core\Tests\LaravelTestCase;
use Laraplate\Core\Tests\Support\FixtureTree;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;
use Laraplate\Probe\Models\Gadget;

uses(UsesVendorLayoutFixture::class);

beforeEach(function (): void {
    $this->useVendorLayoutFixture();
    $this->fixtureTree = FixtureTree::fingerprint($this->vendorLayoutRoot());
    $this->savedModels = ['all' => HelpersCache::getModels('all'), 'active' => HelpersCache::getModels('active')];
    $this->savedFromGlobalHelpers = HandleTestContext::$models_from_global_helpers;
    $this->savedModuleBase = HandleTestContext::$module_base;
    $this->blog = base_path('Modules/Blog');
    $this->blogExisted = is_dir($this->blog);
});

afterEach(function (): void {
    foreach ($this->savedModels as $key => $models) {
        $models === null ? HelpersCache::clearModels() : HelpersCache::setModels($key, $models);
    }

    HandleTestContext::$models_from_global_helpers = $this->savedFromGlobalHelpers;
    HandleTestContext::$module_base = $this->savedModuleBase;

    if (! $this->blogExisted) {
        File::deleteDirectory($this->blog);
    }
});

/**
 * The console tests of the translation commands shadow module_path() in the command namespace for the rest of the
 * process, with a path under the Core directory. Pointing their module base at the fixture makes it right again.
 */
function pointConsoleModulePathsAtTheProbe(): void
{
    HandleTestContext::$module_base = dirname(__DIR__, 2) . '/Stubs/VendorLayout/vendor/getlaraplate/laraprobe';
}

/**
 * Lets the commands see the fixture model only, as the one the prompts offer.
 */
function offerOnlyTheProbeModel(): void
{
    pointConsoleModulePathsAtTheProbe();

    // A translation model first: it is filtered out, which leaves the options keyed, as the prompt of make:translation needs.
    HelpersCache::setModels('all', ['App\\Models\\Translations\\NoteTranslation', Gadget::class]);
    HelpersCache::setModels('active', ['App\\Models\\Translations\\NoteTranslation', Gadget::class]);
    HandleTestContext::$models_from_global_helpers = true;
}

/**
 * The refusal a writing command gives: it fails and says which module cannot be written to.
 */
function expectRefusal(PendingCommand $command): void
{
    $command->expectsOutputToContain('Module "Probe" is installed by Composer')->assertExitCode(1);
}

it('refuses to write inside vendor', function (): void {
    $guard = app(ModuleWriteGuard::class);
    $module = $this->vendorLayoutModulePath();

    expect(fn () => $guard->assertWritable($module . '/app/Models/Gadget.php'))
        ->toThrow(ModuleNotWritableException::class, 'Module "Probe" is installed by Composer')
        ->and(fn () => $guard->assertWritable($module . '/database/migrations/not/yet/there.php'))
        ->toThrow(ModuleNotWritableException::class, 'Copy or extend the class in the application');
});

it('allows writing into the host modules and the application', function (): void {
    $guard = app(ModuleWriteGuard::class);

    $guard->assertWritable(module_path('Core', 'app/Models/User.php'));
    $guard->assertWritable(app_path('Models/NotYet.php'));
    $guard->assertWritable(base_path('Modules/Blog/database/migrations/x.php'));

    expect($guard->isInsideVendor(module_path('Core')))->toBeFalse();
});

it('judges the vendor segment below the application, not above it', function (): void {
    $root = sys_get_temp_dir() . '/guard-' . bin2hex(random_bytes(4)) . '/vendor/site';
    File::ensureDirectoryExists($root . '/Modules/Blog');
    $original = base_path();

    try {
        $this->app->setBasePath($root);
        $guard = app(ModuleWriteGuard::class);

        expect($guard->isInsideVendor($root . '/Modules/Blog/app/Models/Post.php'))->toBeFalse()
            ->and($guard->isInsideVendor($root . '/vendor/getlaraplate/laracore/app/X.php'))->toBeTrue();
    } finally {
        $this->app->setBasePath($original);
        File::deleteDirectory(dirname($root, 2));
    }
});

it('lets generators write into an application module', function (): void {
    expect($this->blogExisted)->toBeFalse();

    File::ensureDirectoryExists($this->blog . '/app/Models');
    File::put($this->blog . '/module.json', (string) json_encode(['name' => 'Blog', 'alias' => 'blog', 'providers' => []]));
    File::put($this->blog . '/composer.json', (string) json_encode([
        'name' => 'app/blog',
        'autoload' => ['psr-4' => ['Modules\\Blog\\' => 'app/']],
    ]));
    File::put($this->blog . '/app/Models/Article.php', <<<'PHP'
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

    foreach (spl_autoload_functions() as $loader) {
        if (is_array($loader) && $loader[0] instanceof Composer\Autoload\ClassLoader) {
            $loader[0]->addPsr4('Modules\\Blog\\', $this->blog . '/app/');
        }
    }

    // The repository memoises its scan: Blog must exist before the fixture builds a fresh one.
    $this->useVendorLayoutFixture();
    $this->app->make(Nwidart\Modules\Contracts\ActivatorInterface::class)->setActiveByName('Blog', true);

    File::ensureDirectoryExists($this->blog . '/database/migrations');

    // The prompt offers the models the helper lists: a translation first leaves the options keyed, as the command reads them.
    HelpersCache::setModels('all', ['App\\Models\\Translations\\NoteTranslation', Modules\Blog\Models\Article::class]);
    HandleTestContext::$models_from_global_helpers = true;
    HandleTestContext::$module_base = $this->blog;

    $this->artisan('make:translation')
        ->expectsChoice('Select from available models', 1, [1 => Modules\Blog\Models\Article::class])
        ->expectsChoice('Select the fillable attributes to move to the translation model', ['title'], ['title'])
        ->assertExitCode(0);

    expect($this->blog . '/app/Models/Translations/ArticleTranslation.php')->toBeFile()
        ->and(glob($this->blog . '/database/migrations/*_create_article_translations_table.php') ?: [])->toHaveCount(1);
});

dataset('writing commands', [
    'make:translation' => [static function (LaravelTestCase $test): void {
        offerOnlyTheProbeModel();

        expectRefusal($test->artisan('make:translation')->expectsChoice('Select from available models', 1, [1 => Gadget::class]));
    }],
    'make:model-translatable' => [static function (LaravelTestCase $test): void {
        offerOnlyTheProbeModel();

        expectRefusal($test->artisan('make:model-translatable')->expectsChoice('Select the model to make translatable', 1, [1 => Gadget::class]));
    }],
    'make:model' => [static function (LaravelTestCase $test): void {
        pointConsoleModulePathsAtTheProbe();

        expectRefusal($test->artisan('make:model', ['name' => 'Laraplate\\Probe\\Models\\Widget']));
    }],
    'model:locked-add' => [static function (LaravelTestCase $test): void {
        expectRefusal($test->artisan('model:locked-add', ['model' => 'Gadget', '--namespace' => 'Laraplate\\Probe\\Models']));
    }],
    'model:soft-deletes-add' => [static function (LaravelTestCase $test): void {
        expectRefusal($test->artisan('model:soft-deletes-add', ['model' => 'Gadget', '--namespace' => 'Laraplate\\Probe\\Models']));
    }],
    'model:soft-deletes-remove' => [static function (LaravelTestCase $test): void {
        expectRefusal($test->artisan('model:soft-deletes-remove', ['model' => 'Gadget', '--namespace' => 'Laraplate\\Probe\\Models']));
    }],
    'models:declare-columns' => [static function (LaravelTestCase $test): void {
        $helper = sys_get_temp_dir() . '/_ide_helper_models_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($helper, "<?php\n\nnamespace Laraplate\\Probe\\Models{\n/**\n * @property int \$id\n * @mixin \\Eloquent\n */\n\tclass Gadget extends \\Eloquent {}\n}\n");

        try {
            expectRefusal($test->artisan('models:declare-columns', ['--module' => ['Probe'], '--from' => $helper]));
        } finally {
            unlink($helper);
        }
    }],
    'lang:check-translations' => [static function (LaravelTestCase $test): void {
        expectRefusal($test->artisan('lang:check-translations'));
    }],
]);

it('refuses every writing command on a vendor module and leaves the module untouched', function (Closure $run): void {
    $run($this);

    expect(FixtureTree::fingerprint($this->vendorLayoutRoot()))->toBe($this->fixtureTree)
        ->and(base_path('Modules/Probe'))->not->toBeDirectory();
})->with('writing commands');
