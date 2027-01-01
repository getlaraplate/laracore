<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Filament\Support\PanelAbilities;
use Laraplate\Core\Models\User;
use Laraplate\Core\Overrides\CustomSoftDeletingScope;
use Laraplate\Core\Support\PermissionName;
use Override;

/**
 * Lets the page of a record in the bin open, for a resource whose model is soft deleted.
 *
 * Only who may restore or delete for good gets there: for anybody else the record stays not found. The header
 * actions Restore and Delete for good follow the same permissions. The list is not touched, it has its own filter.
 * The page itself writes nothing else: {@see KeepsDeletedRecordsReadOnly}, {@see IsReadOnlyForDeletedOwner}.
 *
 * Both scopes are named because Eloquent removes a scope by its class name: `SoftDeletingScope` alone leaves
 * {@see CustomSoftDeletingScope}, the one Core's models carry, in place.
 *
 * @phpstan-require-extends Resource
 */
trait OpensDeletedRecords
{
    /**
     * @return Builder<Model>
     */
    #[Override]
    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        $query = parent::getRecordRouteBindingEloquentQuery();

        if (! static::mayOpenDeletedRecords()) {
            return $query;
        }

        return $query->withoutGlobalScopes([SoftDeletingScope::class, CustomSoftDeletingScope::class]);
    }

    /**
     * Who may be on the page of a deleted record: this is what its pages ask, on every request. The answer is about the
     * record, so a policy that refuses this one refuses its page too. For a live record it is the resource's own.
     */
    #[Override]
    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return static::deletedRecordPageResponse($record) ?? parent::getEditAuthorizationResponse($record);
    }

    #[Override]
    public static function getViewAuthorizationResponse(Model $record): Response
    {
        return static::deletedRecordPageResponse($record) ?? parent::getViewAuthorizationResponse($record);
    }

    #[Override]
    public static function getRestoreAuthorizationResponse(Model $record): Response
    {
        return static::currentUserHolds('restore') ? parent::getRestoreAuthorizationResponse($record) : Response::deny();
    }

    #[Override]
    public static function getForceDeleteAuthorizationResponse(Model $record): Response
    {
        return static::currentUserHolds('forceDelete') ? parent::getForceDeleteAuthorizationResponse($record) : Response::deny();
    }

    /**
     * A resource that denies one of the two operations to everybody (`get…AnyAuthorizationResponse()`) does not open
     * its deleted records for the sake of that one.
     */
    protected static function mayOpenDeletedRecords(): bool
    {
        return (static::currentUserHolds('restore') && static::getRestoreAnyAuthorizationResponse()->allowed())
            || (static::currentUserHolds('forceDelete') && static::getForceDeleteAnyAuthorizationResponse()->allowed());
    }

    protected static function deletedRecordPageResponse(Model $record): ?Response
    {
        if (! method_exists($record, 'trashed') || ! $record->trashed()) {
            return null;
        }

        $may_restore = static::getRestoreAnyAuthorizationResponse()->allowed() && static::getRestoreAuthorizationResponse($record)->allowed();
        $may_delete_for_good = static::getForceDeleteAnyAuthorizationResponse()->allowed() && static::getForceDeleteAuthorizationResponse($record)->allowed();

        return $may_restore || $may_delete_for_good ? Response::allow() : Response::denyAsNotFound();
    }

    protected static function currentUserHolds(string $operation): bool
    {
        $user = Auth::user();

        return $user instanceof User && PanelAbilities::holds($user, PermissionName::forClass(static::getModel(), $operation));
    }
}
