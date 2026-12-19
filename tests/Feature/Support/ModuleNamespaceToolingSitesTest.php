<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laraplate\Core\Console\CreateEntityCommand;
use Laraplate\Core\Console\DeclareModelColumnsCommand;
use Laraplate\Core\Console\MakeFilamentResourcesCommand;
use Laraplate\Core\Console\ModelMakeCommand;
use Laraplate\Core\Console\TranslationMakeCommand;
use Laraplate\Core\Filament\FilamentTraitResolver;
use Laraplate\Core\Filament\Utils\AttributeLabelResolver;
use Laraplate\Core\Filament\Utils\HasTable;
use Laraplate\Core\Models\Entity;
use Laraplate\Core\Models\Pivot\Presettable;
use Laraplate\Core\Models\Preset;
use Laraplate\Core\Tests\Stubs\FakeModuleTree;
use Laraplate\Core\Tests\Stubs\Locking\LockedAddCommandTestDouble;
use Symfony\Component\Console\Command\Command as BaseCommand;

/**
 * The opening of a pattern matching a path inside the Blog module directory. The console commands call
 * module_path() unqualified, and a fixture loaded by another test redefines it in their namespace with a base of
 * its own, so a path is matched on the module directory name rather than on the whole tree path.
 */
const MODULE_NAMESPACE_TOOLING_BLOG_DIRECTORY = '#/Blog/+';

beforeEach(function (): void {
    $this->previousModulesConfig = config('modules');

    config()->set('modules.paths.generator.model.path', 'app/Models');
    config()->set('modules.paths.generator.migration.path', 'database/migrations');

    $this->tree = new FakeModuleTree(Container::getInstance())
        ->module('Blog', 'Blog', 'Acme\\Blog')
        ->install();
});

afterEach(function (): void {
    $this->tree->cleanUp();
    config()->set('modules', $this->previousModulesConfig);
});

/**
 * Invokes a non-public method on an instance of the class built without its constructor.
 *
 * @param  class-string  $class
 */
function module_namespace_tooling_call(string $class, string $method, mixed ...$arguments): mixed
{
    $instance = new ReflectionClass($class)->newInstanceWithoutConstructor();

    return new ReflectionMethod($class, $method)->invoke($instance, ...$arguments);
}

it('finds the module of a generated Filament class from the root the module declares', function (): void {
    expect(FilamentTraitResolver::moduleFromFqn('Acme\\Blog\\Filament\\Resources\\Posts\\Tables\\PostsTable'))->toBe('Blog')
        ->and(FilamentTraitResolver::moduleFromFqn('Modules\\Blog\\Filament\\Resources\\Posts\\Tables\\PostsTable'))->toBeNull()
        ->and(FilamentTraitResolver::moduleFromFqn('App\\Filament\\Resources\\Users\\Tables\\UsersTable'))->toBeNull()
        ->and(FilamentTraitResolver::resolve('Acme\\Blog\\Filament\\Resources\\Posts\\Tables\\PostsTable', 'HasTable'))->toBe(HasTable::class);
});

it('reads the lang group of a model from the root its module declares', function (): void {
    $resolver = new AttributeLabelResolver();

    expect($resolver->groupFor('Acme\\Blog\\Models\\Post'))->toBe('blog')
        ->and($resolver->groupFor('Modules\\Blog\\Models\\Post'))->toBe('app');
});

it('builds the classes a generator writes from the root the module declares', function (): void {
    expect(module_namespace_tooling_call(MakeFilamentResourcesCommand::class, 'resourceNamespace', 'Blog'))->toBe('Acme\\Blog\\Filament\\Resources')
        ->and(module_namespace_tooling_call(MakeFilamentResourcesCommand::class, 'resourceNamespace', 'App'))->toBe('App\\Filament\\Resources')
        ->and(module_namespace_tooling_call(CreateEntityCommand::class, 'entityModelClassOf', 'Blog'))->toBe('Acme\\Blog\\Models\\Entity');
});

it('treats a class under any installed module root as a project model', function (string $class, bool $expected): void {
    expect(module_namespace_tooling_call(DeclareModelColumnsCommand::class, 'isProjectModel', $class))->toBe($expected);
})->with([
    'module model' => ['Acme\\Blog\\Models\\Post', true],
    'application model' => ['App\\Models\\Post', true],
    'module override' => ['Acme\\Blog\\Overrides\\Model', false],
    'vendor model' => ['Vendor\\Package\\Models\\Post', false],
]);

it('places a module model in the directory of the module whose root contains it', function (): void {
    $command = app(ModelMakeCommand::class);
    $command->setLaravel(app());

    $qualify = new ReflectionMethod(ModelMakeCommand::class, 'qualifyClass');
    $path = new ReflectionMethod(ModelMakeCommand::class, 'getPath');

    expect($qualify->invoke($command, 'Acme\\Blog\\Models\\Post'))->toBe('Acme\\Blog\\Models\\Post')
        ->and($path->invoke($command, 'Acme\\Blog\\Models\\Post'))->toMatch(MODULE_NAMESPACE_TOOLING_BLOG_DIRECTORY . 'app/Models/Post\.php$#');
});

it('writes the translation of a module model into the module whose root contains it', function (): void {
    $command = app(TranslationMakeCommand::class);
    $command->setLaravel(app());

    $paths = new ReflectionMethod(TranslationMakeCommand::class, 'resolveOutputPaths')->invoke($command, 'Acme\\Blog\\Models\\Post');

    expect($paths['new_class_path'])->toMatch(MODULE_NAMESPACE_TOOLING_BLOG_DIRECTORY . 'app/Models/Translations/$#')
        ->and($paths['new_migration_path'])->toMatch(MODULE_NAMESPACE_TOOLING_BLOG_DIRECTORY . 'database/migrations/$#');
});

it('maps a Core class onto the module of a concrete preset through the module root', function (): void {
    $class = 'Acme\\Blog\\Models\\Preset';

    if (! class_exists($class, false)) {
        $this->tree->file('Blog', 'app/Models/Preset.php', sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Acme\\Blog\\Models;\n\nfinal class Preset extends \\%s\n{\n    protected static function getRelatedModelClass(): string\n    {\n        return \\%s::class;\n    }\n}\n",
            Preset::class,
            Entity::class,
        ));

        require_once $this->tree->pathOf('Blog') . '/app/Models/Preset.php';
    }

    expect(module_namespace_tooling_call($class, 'getModuleModelClass', Presettable::class))
        ->toBe('Acme\\Blog\\Models\\Pivot\\Presettable');
});

it('writes the locking migration of a model into the module whose root contains it', function (): void {
    $this->tree->classFile('Blog', 'app/Models/LockProbePost.php', 'Acme\\Blog\\Models\\LockProbePost', Model::class);

    $files = Mockery::mock(Filesystem::class);
    $files->shouldReceive('isDirectory')->once()
        ->with(Mockery::on(static fn (string $directory): bool => preg_match(MODULE_NAMESPACE_TOOLING_BLOG_DIRECTORY . 'database/migrations$#', $directory) === 1))
        ->andReturnTrue();
    $files->shouldReceive('exists')->once()->andReturnTrue();
    $files->shouldReceive('put')->never();

    $command = new LockedAddCommandTestDouble($files);
    $command->argModel = 'LockProbePost';
    $command->argNamespace = 'Acme\\Blog\\Models';
    $command->stubPath = dirname(__DIR__, 3) . '/app/Locking/Stubs/add_locked_column_to_table.stub';

    expect($command->handle())->toBe(BaseCommand::SUCCESS);
});

it('lists the routes of a controller under the module whose root contains it', function (): void {
    Route::get('module-namespace-probe/blog', ['Acme\\Blog\\Http\\Controllers\\ProbeController', 'index']);
    Route::get('module-namespace-probe/app', ['App\\Http\\Controllers\\ProbeController', 'index']);

    $uris = static fn (?string $module): array => array_values(array_filter(
        array_map(static fn (RoutingRoute $route): string => $route->uri(), routes(false, $module)),
        static fn (string $uri): bool => str_starts_with($uri, 'module-namespace-probe/'),
    ));

    expect($uris('Blog'))->toBe(['module-namespace-probe/blog'])
        ->and($uris('App'))->toBe(['module-namespace-probe/app'])
        ->and($uris(null))->toBe(['module-namespace-probe/app', 'module-namespace-probe/blog']);
});
