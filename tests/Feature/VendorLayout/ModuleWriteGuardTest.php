<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Laraplate\Core\Exceptions\ModuleNotWritableException;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Support\ModuleWriteGuard;
use Laraplate\Core\Tests\Fixtures\HandleTestContext;
use Laraplate\Core\Tests\LaravelTestCase;
use Laraplate\Core\Tests\Support\FixtureTree;
use Laraplate\Core\Tests\Support\UsesVendorLayoutFixture;
use Laraplate\Core\Tests\Support\VendorLayoutTestKit;
use Laraplate\Probe\Models\Gadget;
use Modules\Blog\Models\Article;
use Nwidart\Modules\Contracts\ActivatorInterface;

uses(UsesVendorLayoutFixture::class);

beforeEach(function (): void {
    $this->savedModels = ['all' => HelpersCache::getModels('all'), 'active' => HelpersCache::getModels('active')];
    $this->savedFromGlobalHelpers = HandleTestContext::$models_from_global_helpers;
    $this->savedModuleBase = HandleTestContext::$module_base;
    $this->blogExisted = is_dir(VendorLayoutTestKit::blogPath());
});

afterEach(function (): void {
    foreach ($this->savedModels as $key => $models) {
        $models === null ? HelpersCache::clearModels() : HelpersCache::setModels($key, $models);
    }

    HandleTestContext::$models_from_global_helpers = $this->savedFromGlobalHelpers;
    HandleTestContext::$module_base = $this->savedModuleBase;

    if (! $this->blogExisted) {
        VendorLayoutTestKit::removeBlogModule();
    }
});

dataset('writing commands', [
    'make:translation' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::offerOnlyTheProbeModel();

        VendorLayoutTestKit::expectRefusal($test->artisan('make:translation')->expectsChoice('Select from available models', Gadget::class, [Gadget::class]));
    }],
    'make:translation, a translation model listed first' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::offerOnlyTheProbeModel();
        // The filter drops the translation model and leaves the key of Gadget at 1: the prompt must still get a list.
        HelpersCache::setModels('all', ['App\\Models\\Translations\\NoteTranslation', Gadget::class]);

        VendorLayoutTestKit::expectRefusal($test->artisan('make:translation')->expectsChoice('Select from available models', Gadget::class, [Gadget::class]));
    }],
    'make:model-translatable' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::offerOnlyTheProbeModel();

        VendorLayoutTestKit::expectRefusal($test->artisan('make:model-translatable')->expectsChoice('Select the model to make translatable', Gadget::class, [Gadget::class]));
    }],
    'make:model' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::pointConsoleModulePathsAtTheProbe();

        VendorLayoutTestKit::expectRefusal($test->artisan('make:model', ['name' => 'Laraplate\\Probe\\Models\\Widget']));
    }],
    'model:locked-add' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::expectRefusal($test->artisan('model:locked-add', ['model' => 'Gadget', '--namespace' => 'Laraplate\\Probe\\Models']));
    }],
    'model:soft-deletes-add' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::expectRefusal($test->artisan('model:soft-deletes-add', ['model' => 'Gadget', '--namespace' => 'Laraplate\\Probe\\Models']));
    }],
    'model:soft-deletes-remove' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::expectRefusal($test->artisan('model:soft-deletes-remove', ['model' => 'Gadget', '--namespace' => 'Laraplate\\Probe\\Models']));
    }],
    'models:declare-columns' => [static function (LaravelTestCase $test): void {
        $helper = sys_get_temp_dir() . '/_ide_helper_models_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($helper, "<?php\n\nnamespace Laraplate\\Probe\\Models{\n/**\n * @property int \$id\n * @mixin \\Eloquent\n */\n\tclass Gadget extends \\Eloquent {}\n}\n");

        try {
            VendorLayoutTestKit::expectRefusal($test->artisan('models:declare-columns', ['--module' => ['Probe'], '--from' => $helper]));
        } finally {
            unlink($helper);
        }
    }],
    'lang:check-translations' => [static function (LaravelTestCase $test): void {
        VendorLayoutTestKit::expectRefusal($test->artisan('lang:check-translations'));
    }],
]);

describe('a vendor module', function (): void {
    beforeEach(function (): void {
        $this->useVendorLayoutFixture();
        $this->fixtureTree = FixtureTree::fingerprint($this->vendorLayoutRoot());
    });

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

    it('refuses every writing command on a vendor module and leaves the module untouched', function (Closure $run): void {
        $run($this);

        expect(FixtureTree::fingerprint($this->vendorLayoutRoot()))->toBe($this->fixtureTree)
            ->and(base_path('Modules/Probe'))->not->toBeDirectory();
    })->with('writing commands');
});

it('lets generators write into an application module', function (): void {
    expect($this->blogExisted)->toBeFalse();

    // The repository memoises its scan: Blog must exist before the fixture builds a fresh one.
    VendorLayoutTestKit::writeBlogModule();
    $this->useVendorLayoutFixture();
    $this->app->make(ActivatorInterface::class)->setActiveByName('Blog', true);

    $blog = VendorLayoutTestKit::blogPath();
    File::ensureDirectoryExists($blog . '/database/migrations');

    // The prompt offers the models the helper lists, unfiltered: the answer is the class name, not a key.
    HelpersCache::setModels('all', [Article::class]);
    HandleTestContext::$models_from_global_helpers = true;
    HandleTestContext::$module_base = $blog;

    $this->artisan('make:translation')
        ->expectsChoice('Select from available models', Article::class, [Article::class])
        ->expectsChoice('Select the fillable attributes to move to the translation model', ['title'], ['title'])
        ->assertExitCode(0);

    expect($blog . '/app/Models/Translations/ArticleTranslation.php')->toBeFile()
        ->and(glob($blog . '/database/migrations/*_create_article_translations_table.php') ?: [])->toHaveCount(1);
});

it('names an answer of make:translation that is not one of the offered models', function (): void {
    VendorLayoutTestKit::offerOnlyTheProbeModel();

    $this->artisan('make:translation')
        ->expectsChoice('Select from available models', 'App\\Models\\Missing', [Gadget::class])
        ->expectsOutputToContain('App\\Models\\Missing is not one of the models offered.')
        ->assertExitCode(1);
});
