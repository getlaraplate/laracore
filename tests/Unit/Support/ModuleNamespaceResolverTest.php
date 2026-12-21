<?php

declare(strict_types=1);

use Laraplate\Core\Support\ModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\ModuleNamespaceFixture;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

beforeEach(function (): void {
    $this->fixture = new ModuleNamespaceFixture();
    $this->resolver = new ModuleNamespaceResolver($this->fixture->repository());
});

afterEach(function (): void {
    $this->fixture->cleanUp();
});

it('reads the root a module declares and falls back to the configured namespace', function (): void {
    expect($this->resolver->rootOf('Blog'))->toBe('Acme\\Blog')
        ->and($this->resolver->rootOf('Inventory'))->toBe('Modules\\Inventory');
});

it('builds a class name inside a module root', function (): void {
    expect($this->resolver->classIn('Blog', 'Models\\Post'))->toBe('Acme\\Blog\\Models\\Post')
        ->and($this->resolver->classIn('Blog', '\\Models\\Post'))->toBe('Acme\\Blog\\Models\\Post');
});

it('names the module whose root is a prefix of a class', function (): void {
    expect($this->resolver->moduleOfClass('Acme\\Blog\\Models\\Post'))->toBe('Blog')
        ->and($this->resolver->moduleOfClass('Modules\\Inventory\\Models\\Item'))->toBe('Inventory')
        ->and($this->resolver->moduleOfClass('Acme\\BlogExtra\\X'))->toBeNull()
        ->and($this->resolver->moduleOfClass('App\\Models\\User'))->toBeNull();
});

it('names the module whose directory contains a path, existing or not', function (): void {
    $blog = $this->fixture->blogPath();

    expect($this->resolver->moduleOfPath($blog . '/app/Models/Post.php'))->toBe('Blog')
        ->and($this->resolver->moduleOfPath($blog . '/app/Models/NotYet.php'))->toBe('Blog')
        ->and($this->resolver->moduleOfPath($this->fixture->base . '/BlogExtra/app/X.php'))->toBe('BlogExtra')
        ->and($this->resolver->moduleOfPath($this->fixture->base . '/Blogger/X.php'))->toBeNull()
        ->and($this->resolver->moduleOfPath('/elsewhere/X.php'))->toBeNull();
});

it('names the innermost module when one module directory nests in another', function (): void {
    $outer = Mockery::mock(Module::class);
    $outer->shouldReceive('getName')->andReturn('Blog');
    $outer->shouldReceive('getPath')->andReturn($this->fixture->blogPath());
    $inner = Mockery::mock(Module::class);
    $inner->shouldReceive('getName')->andReturn('Gallery');
    $inner->shouldReceive('getPath')->andReturn($this->fixture->blogPath() . '/vendor/acme/gallery');
    $repository = Mockery::mock(RepositoryInterface::class);
    $repository->shouldReceive('all')->andReturn(['blog' => $outer, 'gallery' => $inner]);
    $resolver = new ModuleNamespaceResolver($repository);

    expect($resolver->moduleOfPath($this->fixture->blogPath() . '/vendor/acme/gallery/app/Photo.php'))->toBe('Gallery')
        ->and($resolver->moduleOfPath($this->fixture->blogPath() . '/vendor/acme/galleryish/X.php'))->toBe('Blog')
        ->and($resolver->moduleOfPath($this->fixture->blogPath() . '/app/Models/Post.php'))->toBe('Blog');
});

it('reads a module composer file once per process', function (): void {
    expect($this->resolver->rootOf('Blog'))->toBe('Acme\\Blog');

    unlink($this->fixture->blogPath() . '/composer.json');

    expect($this->resolver->rootOf('Blog'))->toBe('Acme\\Blog');
});

it('lists the module directories once per process', function (): void {
    $listed = 0;
    $module = Mockery::mock(Module::class);
    $module->shouldReceive('getName')->andReturn('Blog');
    $module->shouldReceive('getPath')->andReturn($this->fixture->blogPath());
    $repository = Mockery::mock(RepositoryInterface::class);
    $repository->shouldReceive('all')->andReturnUsing(static function () use (&$listed, $module): array {
        $listed++;

        return ['blog' => $module];
    });
    $resolver = new ModuleNamespaceResolver($repository);

    expect($resolver->moduleOfPath($this->fixture->blogPath() . '/app/A.php'))->toBe('Blog')
        ->and($resolver->moduleOfPath($this->fixture->blogPath() . '/app/B.php'))->toBe('Blog')
        ->and($resolver->moduleOfPath('/elsewhere/X.php'))->toBeNull()
        ->and($listed)->toBe(1);
});

it('reads the root of a psr-4 prefix mapped to several folders, one of them the app folder', function (): void {
    file_put_contents(
        $this->fixture->blogPath() . '/composer.json',
        (string) json_encode(['autoload' => ['psr-4' => ['Acme\\Blog\\Tests\\' => ['tests/'], 'Acme\\Blog\\' => ['src/', 'app/']]]]),
    );

    expect((new ModuleNamespaceResolver($this->fixture->repository()))->rootOf('Blog'))->toBe('Acme\\Blog');
});

it('keeps one root per module whatever the case of the name it is asked with', function (): void {
    expect($this->resolver->rootOf('Blog'))->toBe('Acme\\Blog');

    unlink($this->fixture->blogPath() . '/composer.json');

    expect($this->resolver->rootOf('blog'))->toBe('Acme\\Blog')
        ->and($this->resolver->rootOf('BLOG'))->toBe('Acme\\Blog')
        ->and($this->resolver->rootOf('blogextra'))->toBe('Modules\\BlogExtra')
        ->and($this->resolver->rootOf('BlogExtra'))->toBe('Modules\\BlogExtra')
        ->and($this->resolver->rootOf('Unknown'))->toBe('Modules\\Unknown');
});

it('names the module of the longest root when one root nests in another', function (): void {
    $this->fixture->declareRoot('BlogExtra', 'Acme\\Blog\\Extra');

    expect($this->resolver->moduleOfClass('Acme\\Blog\\Extra\\Models\\Tag'))->toBe('BlogExtra')
        ->and($this->resolver->moduleOfClass('Acme\\Blog\\Models\\Post'))->toBe('Blog')
        ->and($this->resolver->moduleOfClass('Acme\\Blog\\ExtraModels\\Post'))->toBe('Blog');
});

it('forgets what it memoised when flushed, so a module added later is found', function (): void {
    $modules = [];
    $repository = Mockery::mock(RepositoryInterface::class);
    $repository->shouldReceive('all')->andReturnUsing(static function () use (&$modules): array {
        return $modules;
    });
    $resolver = new ModuleNamespaceResolver($repository);

    expect($resolver->moduleOfPath($this->fixture->blogPath() . '/app/A.php'))->toBeNull()
        ->and($resolver->moduleOfClass('Acme\\Blog\\Models\\Post'))->toBeNull()
        ->and($resolver->rootOf('Blog'))->toBe('Modules\\Blog');

    $module = Mockery::mock(Module::class);
    $module->shouldReceive('getName')->andReturn('Blog');
    $module->shouldReceive('getPath')->andReturn($this->fixture->blogPath());
    $modules = ['blog' => $module];

    expect($resolver->moduleOfPath($this->fixture->blogPath() . '/app/A.php'))->toBeNull();

    $resolver->flush();

    expect($resolver->moduleOfPath($this->fixture->blogPath() . '/app/A.php'))->toBe('Blog')
        ->and($resolver->moduleOfClass('Acme\\Blog\\Models\\Post'))->toBe('Blog')
        ->and($resolver->rootOf('Blog'))->toBe('Acme\\Blog');
});
