<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Illuminate\Container\Container;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Mockery;
use Nwidart\Modules\Contracts\RepositoryInterface;
use Nwidart\Modules\Module;

/**
 * Throwaway module directories with the classes in them, a repository that lists them and a resolver
 * that knows their roots, installed in a container for the length of one test.
 *
 * A module's directory name and its name differ on purpose when a test needs it (laracore holds Core).
 */
final class FakeModuleTree
{
    public readonly string $base;

    /**
     * @var array<string, array{directory: string, root: string}>
     */
    private array $modules = [];

    /**
     * @var array<string, mixed>
     */
    private array $replaced = [];

    /**
     * Names of the modules the repository lists as installed but not enabled.
     *
     * @var list<string>
     */
    private array $disabled = [];

    public function __construct(private readonly Container $container)
    {
        $this->base = sys_get_temp_dir() . '/fake-module-tree-' . bin2hex(random_bytes(6));
        mkdir($this->base, 0o777, true);
    }

    public function module(string $name, string $directory, string $root): self
    {
        $this->modules[$name] = ['directory' => $this->base . '/' . $directory, 'root' => $root];
        mkdir($this->modules[$name]['directory'], 0o777, true);

        return $this;
    }

    /**
     * List a module of the tree as installed but not enabled.
     */
    public function disable(string $name): self
    {
        $this->disabled[] = $name;

        return $this;
    }

    public function pathOf(string $name): string
    {
        return $this->modules[$name]['directory'];
    }

    /**
     * Write a file inside a module.
     */
    public function file(string $module, string $relative, string $contents = ''): self
    {
        $this->write($this->pathOf($module) . '/' . $relative, $contents);

        return $this;
    }

    /**
     * Write a file inside a module that declares a class, and load the class unless it is already loaded.
     *
     * @param  class-string|null  $extends
     */
    public function classFile(string $module, string $relative, string $class, ?string $extends = null): self
    {
        $this->load($this->pathOf($module) . '/' . $relative, $class, $extends);

        return $this;
    }

    /**
     * Declare a class outside any module, such as one under App.
     *
     * @param  class-string|null  $extends
     */
    public function declareClass(string $class, ?string $extends = null): self
    {
        $this->load($this->base . '/declared/' . str_replace('\\', '/', $class) . '.php', $class, $extends);

        return $this;
    }

    public function repository(): RepositoryInterface
    {
        $listed = [];

        foreach ($this->modules as $name => $module) {
            $mock = Mockery::mock(Module::class);
            $mock->shouldReceive('getName')->andReturn($name);
            $mock->shouldReceive('getPath')->andReturn($module['directory']);
            $mock->shouldReceive('getPriority')->andReturn(0);
            $listed[mb_strtolower($name)] = $mock;
        }

        $repository = Mockery::mock(RepositoryInterface::class);
        $repository->shouldReceive('all')->andReturn($listed);
        $repository->shouldReceive('allEnabled')->andReturn(array_filter(
            $listed,
            fn (string $key): bool => ! in_array($key, array_map(mb_strtolower(...), $this->disabled), true),
            ARRAY_FILTER_USE_KEY,
        ));
        $repository->shouldReceive('find')->andReturnUsing(static fn (string $name): ?Module => $listed[mb_strtolower($name)] ?? null);
        $repository->shouldReceive('findOrFail')->andReturnUsing(static fn (string $name): Module => $listed[mb_strtolower($name)]);
        $repository->shouldReceive('config')->andReturnUsing(static fn (string $key, mixed $default = null): mixed => config('modules.' . $key, $default));

        return $repository;
    }

    /**
     * A resolver that knows the modules of the tree and asks the given resolver, usually the real one, about the
     * installed modules, such as the root of Core.
     */
    public function resolver(?IModuleNamespaceResolver $fallback = null): FakeModuleNamespaceResolver
    {
        return new FakeModuleNamespaceResolver(
            array_map(static fn (array $module): string => $module['root'], $this->modules),
            array_map(static fn (array $module): string => $module['directory'], $this->modules),
            $fallback,
        );
    }

    /**
     * Bind the repository, the resolver and a filesystem in the container, remembering what they replace.
     *
     * Everything replaced is read before anything is replaced, so a binding built from another one (the resolver
     * from the repository) is the original. That resolver answers for the modules outside the tree.
     */
    public function install(): self
    {
        foreach (['modules', IModuleNamespaceResolver::class, 'files'] as $abstract) {
            $this->replaced[$abstract] = $this->container->bound($abstract) ? $this->container->make($abstract) : null;
        }

        $installed = $this->replaced[IModuleNamespaceResolver::class];

        foreach (['modules' => $this->repository(), IModuleNamespaceResolver::class => $this->resolver($installed instanceof IModuleNamespaceResolver ? $installed : null), 'files' => new Filesystem()] as $abstract => $instance) {
            $this->container->instance($abstract, $instance);
        }

        Facade::clearResolvedInstance('modules');
        Facade::clearResolvedInstance('files');

        return $this;
    }

    /**
     * Put back what install() replaced and delete the directories.
     */
    public function cleanUp(): void
    {
        foreach ($this->replaced as $abstract => $previous) {
            if ($previous === null) {
                $this->container->forgetInstance($abstract);
                $this->container->offsetUnset($abstract);

                continue;
            }

            $this->container->instance($abstract, $previous);
        }

        Facade::clearResolvedInstance('modules');
        Facade::clearResolvedInstance('files');

        new Filesystem()->deleteDirectory($this->base);
    }

    /**
     * @param  class-string|null  $extends
     */
    private function load(string $file, string $class, ?string $extends): void
    {
        $namespace = mb_substr($class, 0, (int) mb_strrpos($class, '\\'));
        $short_name = mb_substr($class, mb_strlen($namespace) + 1);
        $parent = $extends === null ? '' : ' extends \\' . mb_ltrim($extends, '\\');

        $this->write($file, "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nclass {$short_name}{$parent}\n{\n}\n");

        // The file is on disk for every tree, the class is declared once per process.
        if (! class_exists($class, false)) {
            require_once $file;
        }
    }

    private function write(string $file, string $contents): void
    {
        if (! is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }

        file_put_contents($file, $contents);
    }
}
