<?php

declare(strict_types=1);

namespace Laraplate\Core\Models;

use BackedEnum;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Cache\HasCache;
use Laraplate\Core\Contracts\ILockableModel;
use Laraplate\Core\Contracts\ISoftDeletableModel;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Database\Factories\RoleFactory;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Locking\Traits\HasLocks;
use Laraplate\Core\Models\Concerns\HasClosureTable;
use Laraplate\Core\Models\Concerns\HasValidations;
use Laraplate\Core\Models\Concerns\HasVersions;
use Laraplate\Core\Models\Concerns\ReturnsVersionedRelations;
use Laraplate\Core\Models\Pivot\ModelHasRole;
use Laraplate\Core\Observers\RoleObserver;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\SoftDeletes\SoftDeletes;
use Override;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Models\Role as BaseRole;

/**
 * @property int $id
 * @property string $name The name of the role
 * @property string $guard_name The guard name of the role
 * @property string|null $description The description of the role
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 * @property \Carbon\CarbonImmutable|null $locked_at The date and time when the entity was locked
 * @property int|null $locked_user_id The user who locked the entity
 * @property \Carbon\CarbonImmutable|null $locked_until The moment the lock expires; null means it never does
 * @property int|null $parent_id The parent id of the role
 */
#[ObservedBy([RoleObserver::class])]
final class Role extends BaseRole implements ILockableModel, ISoftDeletableModel, IVersionedModel
{
    use HasCache;
    use HasClosureTable;
    use HasFactory;
    use HasLocks;
    use HasValidations {
        getRules as private getRulesTrait;
    }
    use HasVersions;
    use ReturnsVersionedRelations;
    use SoftDeletes {
        HasVersions::delete insteadof SoftDeletes;
        HasVersions::forceDelete insteadof SoftDeletes;
        SoftDeletes::delete as protected deleteWithTheBin;
        SoftDeletes::forceDelete as protected forceDeleteWithTheBin;
    }

    /**
     * @var string
     */
    #[Override]
    protected $table = CoreTables::Roles->value;

    /**
     * @var array<int,string>
     *
     * @psalm-suppress NonInvariantPropertyType
     * @psalm-suppress NonInvariantDocblockPropertyType
     */
    #[Override]
    protected $fillable = [
        'name',
        'guard_name',
        'description',
    ];

    /**
     * @var array<int,string>
     *
     * @psalm-suppress NonInvariantPropertyType
     * @psalm-suppress NonInvariantDocblockPropertyType
     */
    #[Override]
    protected $hidden = [
        'parent_id',
        'pivot',
    ];

    /**
     * @return BelongsToMany<User>
     */
    #[Override]
    public function users(): BelongsToMany
    {
        return parent::users()->using(ModelHasRole::class);
    }

    #[Override]
    public function getAllPermissions(): Collection
    {
        /** @psalm-suppress UndefinedThisPropertyFetch */
        $permissions = $this->permissions;

        /**
         * @psalm-suppress UndefinedThisPropertyFetch
         *
         * @var Role $parent
         */
        foreach ($this->ancestors as $parent) {
            $permissions = $permissions->merge($parent->permissions);
        }

        return $permissions->sort()->values();
    }

    /**
     * Whether the role, or one of its ancestors, holds a permission on a guard.
     *
     * A role belongs to one guard and only speaks for it: asked about another guard it holds
     * nothing, and so does an ancestor of another guard. A permission missing for the guard
     * is not held, it is not an error.
     *
     * @param  string|null  $guard_name  `null` is the one of the current request, {@see AuthorizationService::guardOfRecords()}.
     */
    public function hasPermission(string $permission, ?string $guard_name = null): bool
    {
        $guard_name ??= AuthorizationService::guardOfRecords();

        if ($this->guard_name !== $guard_name) {
            return false;
        }

        try {
            if (parent::hasPermissionTo($permission, $guard_name)) {
                return true;
            }
        } catch (PermissionDoesNotExist) {
            return false;
        }

        /**
         * @psalm-suppress UndefinedThisPropertyFetch
         *
         * @var Role $parent
         */
        foreach ($this->ancestors as $parent) {
            if ($parent->hasPermission($permission, $guard_name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this role is the superadmin role. Superadmin has a priori full access
     * and must not have any permissions assigned.
     */
    public function isSuperAdminRole(): bool
    {
        return $this->name === config('permission.roles.superadmin');
    }

    /**
     * @param  string|int|array|Permission|Collection|BackedEnum  $permissions
     * @return $this
     */
    public function givePermissionTo(...$permissions): static
    {
        if ($this->isSuperAdminRole()) {
            $this->rejectAnyPermissionForSuperAdmin($permissions);
        }

        return parent::givePermissionTo(...$permissions);
    }

    /**
     * @param  string|int|array|Permission|Collection|BackedEnum  $permissions
     * @return $this
     */
    public function syncPermissions(...$permissions): static
    {
        if ($this->isSuperAdminRole()) {
            $this->rejectAnyPermissionForSuperAdmin($permissions);
        }

        return parent::syncPermissions(...$permissions);
    }

    public function getRules(): array
    {
        $rules = $this->getRulesTrait();
        $rules[self::DEFAULT_RULE] = array_merge($rules[self::DEFAULT_RULE], [
            'guard_name' => ['string', 'max:255'],
            'description' => ['string', 'max:255', 'nullable'],
            // 'locked_at' => ['date', 'nullable'],
        ]);
        $rules['create'] = array_merge($rules['create'], [
            'name' => [
                'required',
                'string',
                'max:255',
                $this->uniqueNameOnGuard(),
            ],
        ]);
        $rules['update'] = array_merge($rules['update'], [
            'name' => [
                'sometimes',
                'string',
                'max:255',
                $this->uniqueNameOnGuard()->ignore($this->id, 'id'),
            ],
        ]);

        return $rules;
    }

    protected static function newFactory(): RoleFactory
    {
        return RoleFactory::new();
    }

    protected function casts(): array
    {
        return [
            'created_at' => 'immutable_datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * Deletes through the bin inside the revision scope opened by {@see HasVersions::delete()}.
     */
    protected function deleteRecord(): ?bool
    {
        return $this->deleteWithTheBin();
    }

    /**
     * Force-deletes through the bin inside the revision scope opened by {@see HasVersions::forceDelete()}.
     */
    protected function forceDeleteRecord(): ?bool
    {
        return $this->forceDeleteWithTheBin();
    }

    /**
     * A role name is unique per guard: the `guest` of `/app` and the `guest` of `/api` are two roles.
     */
    private function uniqueNameOnGuard(): Unique
    {
        $default_guard = config('auth.defaults.guard', 'web');
        $guard_name = $this->guard_name ?? (is_string($default_guard) ? $default_guard : 'web');

        return Rule::unique(CoreTables::Roles->value, 'name')
            ->where('guard_name', $guard_name)
            ->whereNull('deleted_at');
    }

    /**
     * Superadmin role must not have any permission assigned (full access is a priori).
     *
     * @param  array<int, string|int|Permission|Collection|BackedEnum>  $permissions
     *
     * @throws ValidationException
     */
    private function rejectAnyPermissionForSuperAdmin(array $permissions): void
    {
        $to_check = collect($permissions)->flatten()->reject(fn (mixed $p): bool => empty($p));

        if ($to_check->isEmpty()) {
            return;
        }

        throw ValidationException::withMessages([
            'permissions' => [
                __('The superadmin role cannot be assigned any permissions; it has full access by design.'),
            ],
        ]);
    }
}
