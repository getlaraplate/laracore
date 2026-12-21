<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Overrides;

use Illuminate\Container\Container;
use Laraplate\Core\Overrides\ServiceProvider;
use Override;

/**
 * The provider of a module named Probe, with its configuration steps made public and the application's configuration
 * directory pointed at a folder of the test.
 */
final class ProbeConfigServiceProvider extends ServiceProvider
{
    #[Override]
    protected string $name = 'Probe';

    #[Override]
    protected string $nameLower = 'probe';

    public function __construct(Container $app, private readonly string $applicationConfigDirectory)
    {
        parent::__construct($app);
    }

    public function publicRegisterConfig(): void
    {
        $this->registerConfig();
    }

    #[Override]
    protected function applicationConfigPath(string $file): string
    {
        return $this->applicationConfigDirectory . DIRECTORY_SEPARATOR . $file;
    }
}
