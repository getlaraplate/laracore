<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Override;
use RuntimeException;

/**
 * Module requirements that cannot be read: every question throws the failure a test gives.
 */
final readonly class ThrowingModuleDependencies implements ModuleDependencies
{
    public function __construct(private RuntimeException $failure) {}

    /**
     * @return list<string>
     */
    #[Override]
    public function requires(string $package): array
    {
        throw $this->failure;
    }
}
