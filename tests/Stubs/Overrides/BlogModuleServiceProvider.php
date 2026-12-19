<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Overrides;

use Laraplate\Core\Overrides\ModuleServiceProvider;
use Override;

/**
 * The provider of a module named Blog, with its namespace helpers made public.
 */
final class BlogModuleServiceProvider extends ModuleServiceProvider
{
    #[Override]
    protected string $name = 'Blog';

    #[Override]
    protected string $nameLower = 'blog';

    public function publicProviderNamespace(): string
    {
        return $this->providerNamespace();
    }

    public function publicComponentNamespace(): string
    {
        return $this->componentNamespace();
    }

    /**
     * @return list<string>
     */
    public function publicCommandClassesIn(string $commandsSubpath): array
    {
        return $this->commandClassesIn($commandsSubpath);
    }
}
