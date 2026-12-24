<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Laraplate\Core\Install\Contracts\PlatformFacts;
use Override;

/**
 * A platform described by its properties. The defaults are a platform Laraplate runs on.
 */
final class FakePlatformFacts implements PlatformFacts
{
    /**
     * @param  list<string>  $extensions
     * @param  list<string>  $installedPackages
     */
    public function __construct(
        public string $php = '8.5.0',
        public string $laravel = '13.17.0',
        public array $extensions = ['pcntl', 'posix', 'redis', 'sockets', 'intl'],
        public array $installedPackages = [],
        public bool $tty = true,
    ) {}

    #[Override]
    public function phpVersion(): string
    {
        return $this->php;
    }

    #[Override]
    public function laravelVersion(): string
    {
        return $this->laravel;
    }

    /**
     * @return list<string>
     */
    #[Override]
    public function loadedExtensions(): array
    {
        return $this->extensions;
    }

    #[Override]
    public function ttySupported(): bool
    {
        return $this->tty;
    }

    #[Override]
    public function isInstalled(string $package): bool
    {
        return in_array($package, $this->installedPackages, true);
    }
}
