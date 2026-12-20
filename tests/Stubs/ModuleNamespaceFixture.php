<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Mockery;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

/**
 * Builds throwaway module directories and a repository that lists them.
 */
final class ModuleNamespaceFixture
{
    public readonly string $base;

    public function __construct()
    {
        $this->base = sys_get_temp_dir() . '/module-namespace-' . bin2hex(random_bytes(6));

        mkdir($this->base . '/Blog/app/Models', 0o777, true);
        mkdir($this->base . '/Inventory/app', 0o777, true);
        mkdir($this->base . '/BlogExtra/app', 0o777, true);

        file_put_contents(
            $this->base . '/Blog/composer.json',
            (string) json_encode(['autoload' => ['psr-4' => ['Acme\\Blog\\' => 'app/', 'Acme\\Blog\\Tests\\' => 'tests/']]]),
        );
    }

    public function blogPath(): string
    {
        return $this->base . '/Blog';
    }

    public function repository(): RepositoryInterface
    {
        $modules = [];

        foreach (['Blog', 'Inventory', 'BlogExtra'] as $name) {
            $module = Mockery::mock(Module::class);
            $module->shouldReceive('getName')->andReturn($name);
            $module->shouldReceive('getPath')->andReturn($this->base . '/' . $name);
            $modules[mb_strtolower($name)] = $module;
        }

        $repository = Mockery::mock(RepositoryInterface::class);
        $repository->shouldReceive('all')->andReturn($modules);

        return $repository;
    }

    /**
     * Declares the root of a module of the fixture in its composer.json, its app folder mapped to the root.
     */
    public function declareRoot(string $module, string $root): void
    {
        file_put_contents(
            $this->base . '/' . $module . '/composer.json',
            (string) json_encode(['autoload' => ['psr-4' => [$root . '\\' => 'app/']]]),
        );
    }

    public function cleanUp(): void
    {
        foreach (['Blog', 'Inventory', 'BlogExtra'] as $module) {
            $composer = $this->base . '/' . $module . '/composer.json';

            if (is_file($composer)) {
                unlink($composer);
            }
        }

        foreach (['Blog/app/Models', 'Blog/app', 'Blog', 'Inventory/app', 'Inventory', 'BlogExtra/app', 'BlogExtra', ''] as $dir) {
            $path = mb_rtrim($this->base . '/' . $dir, '/');

            if (is_dir($path)) {
                rmdir($path);
            }
        }
    }
}
