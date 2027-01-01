<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament;

use Coolsam\Modules\Traits\CanAccessTrait;
use Filament\Resources\Resource as FilamentResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Support\PermissionName;
use Nwidart\Modules\Facades\Module;
use Override;

/**
 * The base of the resources of the modules, and of those of the application: reached while the module is enabled, by who
 * may read the list, with the rows their ACLs leave. Coolsam's resource of the same purpose asks the first half only.
 */
abstract class Resource extends FilamentResource
{
    use CanAccessTrait;

    #[Override]
    public static function canAccess(): bool
    {
        // A resource of the application is in no module.
        return (Module::find(static::getCurrentModuleName())?->isEnabled() ?? true) && parent::canAccess();
    }

    /**
     * The rows the ACLs of the reading permission leave to who is signed in: the list, the pages of a record and the
     * global search all start from here.
     *
     * @return Builder<Model>
     */
    #[Override]
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $permission = PermissionName::forModel($query->getModel(), ActionEnum::Select->value);
        $user = Auth::user();

        if ($user instanceof User && PanelAbilities::holds($user, $permission)) {
            resolve(AuthorizationService::class)->applyAclFiltersToQuery($query, $permission);
        }

        return $query;
    }
}
