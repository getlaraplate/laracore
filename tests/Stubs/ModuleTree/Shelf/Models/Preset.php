<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\ModuleTree\Shelf\Models;

use Laraplate\Core\Models\Entity;
use Laraplate\Core\Models\Preset as CorePreset;
use Override;

/**
 * The concrete preset of a module whose root is `Laraplate\Core\Tests\Stubs\ModuleTree\Shelf`, nested in Core's own
 * root: a test installs that module in a FakeModuleTree.
 */
final class Preset extends CorePreset
{
    #[Override]
    protected static function getRelatedModelClass(): string
    {
        return Entity::class;
    }
}
