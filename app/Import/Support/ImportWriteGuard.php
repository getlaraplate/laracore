<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Approvals\PendingDeletionLock;
use Laraplate\Core\Authorization\ActingAs;
use Laraplate\Core\Authorization\PermissionExistenceMemo;
use Laraplate\Core\Casts\ActionEnum;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Contracts\IValidatableModel;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\Translation\Definitions\ITranslated;
use Laraplate\Core\Support\PermissionName;

/**
 * Asks, for the records an importer writes on behalf of a person, what the CRUD asks around the save and the events of
 * a model do not: the rows the ACL of `update` lets them reach, `restore` for a record that leaves the bin with a plain
 * save, `publish` for its validity, and the related records they can read when a relation is written. A translation and
 * a row of a pivot model are asked of the record they belong to: its permission, its lock, its waiting deletion and its
 * approval.
 *
 * It listens to every model and does nothing unless the code runs as a person ({@see ActingAs}). What it refuses is
 * the failed row of the import.
 */
final readonly class ImportWriteGuard
{
    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function saving(string $event, array $payload): void
    {
        $model = $this->guarded($payload);

        if (! $model instanceof Model) {
            return;
        }

        $this->assertRelatedIsReadable($model);
        $this->assertMayPublish($model);

        if (! $model->exists || $model->isDirty()) {
            $this->assertOwnerMayChange($model);
        }

        // A record created by this row is still being inserted when the importer saves it again.
        if (! $model->exists || $model->wasRecentlyCreated) {
            return;
        }

        $this->assertReachable($model, ActionEnum::Update, $model->getKey());

        if ($model->isDirty('deleted_at') && $model->getAttribute('deleted_at') === null) {
            $this->assertHolds($model, ActionEnum::Restore);
        }
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public function deleting(string $event, array $payload): void
    {
        $model = $this->guarded($payload);

        if ($model instanceof Model) {
            $this->assertRelatedIsReadable($model);
            $this->assertOwnerMayChange($model);
        }
    }

    /**
     * An importer cannot tell a save from a request for approval, and would go on as if the record had changed.
     */
    public function requesting(Modification $modification): void
    {
        throw_if(ActingAs::inProgress(), AuthorizationException::class, 'The change needs an approval.');
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function guarded(array $payload): ?Model
    {
        $model = $payload[0] ?? null;

        return ActingAs::inProgress() && $model instanceof Model ? $model : null;
    }

    /**
     * A translation and a row of a pivot model are written to a table of their own, and no save of their record sees
     * them: the record is asked here what the CRUD asks it before it writes them.
     *
     * @throws AuthorizationException when the author may not update the record, or the change needs an approval
     * @throws LockedModelException when somebody else holds the record, or it is frozen
     * @throws PendingDeletionLock when the deletion of the record waits for approval
     */
    private function assertOwnerMayChange(Model $part): void
    {
        $owner = $this->ownerOf($part);

        // The parts of a record created by this row are part of its insert.
        if (! $owner instanceof Model || ! $owner->exists || $owner->wasRecentlyCreated) {
            return;
        }

        $this->assertHolds($owner, ActionEnum::Update);
        $this->assertReachable($owner, ActionEnum::Update, $owner->getKey());

        throw_if(method_exists($owner, 'blocksWritesByCurrentUser') && $owner->blocksWritesByCurrentUser(), LockedModelException::class, 'This model is locked');

        if (method_exists($owner, 'assertRelationSyncAllowed')) {
            $owner->assertRelationSyncAllowed();
        }

        $locale = $part instanceof ITranslated ? $part->getAttribute('locale') : null;

        throw_if(
            method_exists($owner, 'partsWouldRequireApproval') && (is_string($locale)
                ? $owner->partsWouldRequireApproval([$locale => $part->getAttributes()])
                : $owner->partsWouldRequireApproval([], [$part->getTable()])),
            AuthorizationException::class,
            'The change needs an approval.',
        );
    }

    /**
     * The record a translation or a row of a pivot model belongs to: the instance that is writing it, else the one the
     * translation names as its parent. Null for any other model.
     */
    private function ownerOf(Model $part): ?Model
    {
        if (! $part instanceof ITranslated) {
            $owner = property_exists($part, 'pivotParent') ? $part->pivotParent : null;

            return $owner instanceof Model ? $owner : null;
        }

        $owner = method_exists($part, 'ownerWritingThis') ? $part->ownerWritingThis() : null;

        if ($owner instanceof Model) {
            return $owner;
        }

        // Without global scopes: the owner of a translation is hidden by its locale scope until it has one.
        $owner = $part instanceof IsPartOfParent ? $part->{$part->parentRelation()}()->withoutGlobalScopes()->first() : null;

        return $owner instanceof Model ? $owner : null;
    }

    private function assertMayPublish(Model $model): void
    {
        if (! $model instanceof IValidatableModel) {
            return;
        }

        $keys = [$model::validFromKey(), $model::validToKey()];
        $changes = $model->exists
            ? $model->isDirty($keys)
            : array_filter(array_intersect_key($model->getAttributes(), array_flip($keys)), static fn (mixed $date): bool => $date !== null) !== [];

        if ($changes) {
            $this->assertHolds($model, ActionEnum::Publish);
        }
    }

    /**
     * A row of a pivot model attaches or detaches a record: the CRUD does either only with records the writer reads.
     */
    private function assertRelatedIsReadable(Model $model): void
    {
        $related = property_exists($model, 'pivotRelated') ? $model->pivotRelated : null;

        if (! $related instanceof Model || ! method_exists($model, 'getRelatedKey')) {
            return;
        }

        $this->assertHolds($related, ActionEnum::Select);
        $this->assertReachable($related, ActionEnum::Select, $model->getAttribute($model->getRelatedKey()));
    }

    private function assertHolds(Model $model, ActionEnum $operation): void
    {
        $permission = PermissionName::forModel($model, $operation->value);
        $person = Auth::user();

        throw_unless(
            ! $this->isRegistered($permission) || ($person instanceof User && resolve(AuthorizationService::class)->userHolds($person, $permission)),
            AuthorizationException::class,
            'User cannot ' . $operation->value . ' ' . $model->getTable(),
        );
    }

    /**
     * The row with this key is one the ACL of the permission lets the person reach.
     */
    private function assertReachable(Model $model, ActionEnum $operation, mixed $key): void
    {
        $permission = PermissionName::forModel($model, $operation->value);
        $authorization = resolve(AuthorizationService::class);

        if (! $this->isRegistered($permission) || ! $authorization->hasRowAclFilters($model, $permission)) {
            return;
        }

        $query = $model->newQueryWithoutScopes()->whereKey($key);
        $authorization->applyAclFiltersToQuery($query, $permission);

        throw_unless($query->toBase()->exists(), AuthorizationException::class, 'User cannot ' . $operation->value . ' this row of ' . $model->getTable());
    }

    private function isRegistered(string $permission): bool
    {
        /** @var class-string<Model> $permission_class */
        $permission_class = config('permission.models.permission');

        return PermissionExistenceMemo::exists($permission_class, $permission);
    }
}
