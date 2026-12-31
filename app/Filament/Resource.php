<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament;

use Coolsam\Modules\Traits\CanAccessTrait;
use Filament\Resources\Resource as FilamentResource;
use Laraplate\Core\Filament\Support\CoolsamResourceStandIn;
use Override;

/**
 * The base of the resources of the modules: reached while the module is enabled, by who may read the list.
 *
 * Coolsam's resource of the same purpose stops at the first half: its trait asks the parent only when that is a class
 * of Filament, and for a resource of a module the parent is Coolsam's own. {@see CoolsamResourceStandIn} puts
 * this class in its place, so the resources that extend it get both halves.
 */
abstract class Resource extends FilamentResource
{
    use CanAccessTrait {
        canAccess as private moduleGivesAccess;
    }

    #[Override]
    public static function canAccess(): bool
    {
        return self::moduleGivesAccess() && parent::canAccess();
    }
}
