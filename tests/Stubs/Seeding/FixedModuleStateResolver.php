<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Seeding;

use Laraplate\Core\Seeding\ModuleState;
use Laraplate\Core\Seeding\ModuleStateResolver;
use Override;

final class FixedModuleStateResolver extends ModuleStateResolver
{
    public function __construct(private readonly ModuleState $state) {}

    #[Override]
    public function for(?string $module): ModuleState
    {
        return $this->state;
    }
}
