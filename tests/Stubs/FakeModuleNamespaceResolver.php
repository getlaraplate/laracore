<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Override;

/**
 * A resolver that knows the roots and directories it is given, and asks a real resolver about anything else.
 */
final readonly class FakeModuleNamespaceResolver implements IModuleNamespaceResolver
{
    /**
     * @param  array<string, string>  $roots  module name => namespace root, without a trailing separator
     * @param  array<string, string>  $paths  module name => module directory
     */
    public function __construct(
        private array $roots,
        private array $paths = [],
        private ?IModuleNamespaceResolver $fallback = null,
    ) {}

    #[Override]
    public function rootOf(string $module): string
    {
        return $this->roots[$module] ?? $this->fallback?->rootOf($module) ?? 'Modules\\' . $module;
    }

    #[Override]
    public function classIn(string $module, string $relative): string
    {
        return $this->rootOf($module) . '\\' . mb_ltrim($relative, '\\');
    }

    #[Override]
    public function moduleOfClass(string $class): ?string
    {
        $class = mb_ltrim($class, '\\');
        $found = null;
        $length = 0;

        foreach ($this->roots as $module => $root) {
            if ($length < mb_strlen($root) && str_starts_with($class, $root . '\\')) {
                $found = $module;
                $length = mb_strlen($root);
            }
        }

        return $found ?? $this->fallback?->moduleOfClass($class);
    }

    /**
     * Memoises nothing, so there is nothing to forget.
     */
    #[Override]
    public function flush(): void {}

    #[Override]
    public function moduleOfPath(string $path): ?string
    {
        foreach ($this->paths as $module => $directory) {
            if (str_starts_with($path, mb_rtrim($directory, '/') . '/')) {
                return $module;
            }
        }

        return $this->fallback?->moduleOfPath($path);
    }
}
