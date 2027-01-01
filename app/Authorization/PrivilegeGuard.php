<?php

declare(strict_types=1);

namespace Laraplate\Core\Authorization;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Concerns\HasValidations;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Passkey;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Pivot\ModelHasRole;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * What the permission of a table is not enough for: the records that decide who may do what.
 *
 * - Of an account, who may update the users writes the preferences ({@see self::PREFERENCES}). All the rest, from the
 *   e-mail to a lock, its tokens, its passkeys and its deletion, is written by its owner and by who holds every
 *   permission it holds, guard by guard: for the account of a superadmin, a superadmin.
 * - The name and the guard of a role or a permission, and the role of the superadmin, are written by a superadmin.
 * - Who gives or takes a role, or a permission of a role, holds what it gives.
 * - Nobody changes what they hold themselves: their roles, the permissions of these, the ACLs that narrow them.
 * - The commands of the scheduler are written by a superadmin.
 *
 * The models ask it for every write ({@see HasValidations}), and so do their many-to-many relations, so the answer is
 * the same for the CRUD, the API, an import and the backoffice. A superadmin always passes, and so does the code that
 * runs with nobody signed in: the console, a job without an author, the reset of a password by its link.
 */
final readonly class PrivilegeGuard
{
    /**
     * The columns of an account that say nothing of who it is, how it signs in and what it may do.
     */
    private const array PREFERENCES = ['name', 'lang', 'timezone', 'preferences'];

    public function __construct(private AuthorizationService $authorization) {}

    /**
     * Whether who is signed in may do this to the record, as far as these rules go: the permission is asked elsewhere.
     *
     * @param  Model|class-string<Model>  $subject  The class alone for a record that does not exist yet
     */
    public function allows(Model|string $subject, string $operation): bool
    {
        if (! self::governs($subject)) {
            return true;
        }

        $person = $this->person();

        if (! $person instanceof User) {
            return true;
        }

        return ResolvingAuthorization::resolve(fn (): bool => match (true) {
            $operation === 'select' => true,
            is_a($subject, CronJob::class, true) => false,
            is_string($subject) => true,
            $subject instanceof User => $this->mayWriteAccount($person, $subject, $operation),
            $subject instanceof PersonalAccessToken => $this->mayWriteTokensOf($person, $subject),
            $subject instanceof Passkey => $this->mayWriteAccountOfKey($person, $subject->user_id),
            $subject instanceof Role => $this->mayWriteRole($person, $subject, $operation),
            $subject instanceof Permission => $operation !== 'forceDelete' && $operation !== 'delete' && ! ($subject->exists && $subject->isDirty(['name', 'guard_name'])),
            $subject instanceof ACL => ! $this->narrows($subject, $person),
            default => true,
        });
    }

    /**
     * Whether who is signed in may write of the account more than its preferences, its tokens included.
     */
    public function mayManage(User $account): bool
    {
        $person = $this->person();

        return ! $person instanceof User || ResolvingAuthorization::resolve(fn (): bool => $this->governsAccount($person, $account));
    }

    /**
     * Answers for the accounts of a list in the queries of one, and remembers the answers for its buttons.
     *
     * @param  iterable<mixed>  $accounts  What the query of the list gives: other values than accounts are passed over
     */
    public function prepareFor(iterable $accounts): void
    {
        $person = $this->person();

        if ($person instanceof User) {
            ResolvingAuthorization::resolve(fn () => $this->compare($person, self::keysOf(array_filter([...$accounts], static fn (mixed $account): bool => $account instanceof User))));
        }
    }

    /**
     * Whether who is signed in may give the role to an account, or take it.
     */
    public function mayGiveRole(Role $role): bool
    {
        $person = $this->person();

        return ! $person instanceof User || ResolvingAuthorization::resolve(fn (): bool => $this->holdsAllOf($person, $role));
    }

    /**
     * Whether who is signed in may change which permissions the role has, within those they hold.
     */
    public function mayChangePermissionsOf(Role $role): bool
    {
        $person = $this->person();

        return ! $person instanceof User || ResolvingAuthorization::resolve(
            fn (): bool => ! $this->isTheirs($person, $role) && $this->holdsAllOf($person, $role),
        );
    }

    /**
     * Whether who is signed in may give the permission to a role, or take it.
     */
    public function mayGivePermission(Permission $permission): bool
    {
        $person = $this->person();

        return ! $person instanceof User || ResolvingAuthorization::resolve(
            fn (): bool => $this->authorization->userHolds($person, $permission->name, $permission->guard_name),
        );
    }

    /**
     * The roles who is signed in may give and take, to offer them: null for every role.
     *
     * @return list<int|string>|null
     */
    public function rolesInReach(): ?array
    {
        $person = $this->person();

        return $person instanceof User ? ResolvingAuthorization::resolve(function () use ($person): array {
            $held = $this->permissionKeysOf($person);

            return self::keysOf(Role::query()->with(['permissions', 'ancestors.permissions'])->get()->filter(
                fn (Role $role): bool => ! $this->isTheRoleOfTheSuperadmin($role) && array_diff(self::keysOf($role->getAllPermissions()), $held) === [],
            ));
        }) : null;
    }

    /**
     * The permissions who is signed in may give to a role, to offer them: null for every permission.
     *
     * @return list<int|string>|null
     */
    public function permissionsInReach(): ?array
    {
        $person = $this->person();

        return $person instanceof User ? ResolvingAuthorization::resolve(fn (): array => $this->permissionKeysOf($person)) : null;
    }

    /**
     * For the relations between accounts, roles and permissions, whichever side they are written from.
     *
     * @param  BelongsToMany<Model, Model>  $relation
     * @param  list<int|string>|null  $keys  The related records tied or untied, null for all those tied now
     *
     * @throws AuthorizationException when one of the ties is not theirs to change
     */
    public function assertMayTie(BelongsToMany $relation, ?array $keys): void
    {
        $parent = $relation->getParent();
        $related = $relation->getRelated();

        if (! $this->isATieOfPrivileges($parent, $related) || ! $this->person() instanceof User) {
            return;
        }

        // Part of a deletion for good, which was asked by itself. The ties may go before the record is asked.
        if ($keys === null && method_exists($parent, 'isForceDeleting') && $parent->isForceDeleting()) {
            throw_unless($this->allows($parent, 'forceDelete'), AuthorizationException::class, 'User cannot delete ' . $parent->getTable());

            return;
        }

        $keys ??= $relation->newPivotQuery()->pluck($relation->getRelatedPivotKeyName())->all();

        if ($keys === []) {
            return;
        }

        $others = ResolvingAuthorization::resolve(
            static fn (): Collection => $related->newQueryWithoutScopes()->whereKey($keys)->get(),
        );

        foreach ($others as $other) {
            throw_unless(
                $this->mayTie($parent, $other),
                AuthorizationException::class,
                'User cannot change ' . $relation->getTable(),
            );
        }
    }

    /**
     * Drops what is remembered of who holds what, once a relation between accounts, roles and permissions has changed.
     *
     * @param  BelongsToMany<Model, Model>  $relation
     */
    public function forgetAfterTie(BelongsToMany $relation): void
    {
        if ($this->isATieOfPrivileges($relation->getParent(), $relation->getRelated())) {
            PermissionDecisionMemo::flush();
        }
    }

    /**
     * @param  Model|class-string<Model>  $subject
     */
    private static function governs(Model|string $subject): bool
    {
        foreach ([User::class, Role::class, Permission::class, ACL::class, CronJob::class, PersonalAccessToken::class, Passkey::class] as $class) {
            if (is_a($subject, $class, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  iterable<Model>  $records
     * @return list<int|string>
     */
    private static function keysOf(iterable $records): array
    {
        $keys = [];

        foreach ($records as $record) {
            $key = $record->getKey();

            if (is_int($key) || is_string($key)) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private static function questionAbout(int|string $key): string
    {
        return 'everything that account ' . $key . ' holds';
    }

    private static function isAccountType(mixed $type): bool
    {
        return is_string($type) && is_a(Relation::getMorphedModel($type) ?? $type, User::class, true);
    }

    /**
     * Who is signed in, when these rules bind them: null for nobody, for a superadmin, and while an authorization is
     * being worked out.
     */
    private function person(): ?User
    {
        if (ResolvingAuthorization::inProgress()) {
            return null;
        }

        return ResolvingAuthorization::resolve(static function (): ?User {
            $person = Auth::user();

            return $person instanceof User && ! $person->isSuperAdmin() ? $person : null;
        });
    }

    private function isATieOfPrivileges(Model $parent, Model $related): bool
    {
        return match (true) {
            $parent instanceof User => $related instanceof Role || $related instanceof Permission,
            $parent instanceof Role => $related instanceof User || $related instanceof Permission,
            $parent instanceof Permission => $related instanceof Role || $related instanceof User,
            default => false,
        };
    }

    private function mayTie(Model $one, Model $other): bool
    {
        $sides = [$one, $other];
        $account = array_find($sides, static fn (Model $side): bool => $side instanceof User);
        $role = array_find($sides, static fn (Model $side): bool => $side instanceof Role);
        $permission = array_find($sides, static fn (Model $side): bool => $side instanceof Permission);

        return (! $account instanceof User || $this->mayChangeWhatHolds($account))
            && (! $permission instanceof Permission || $this->mayGivePermission($permission))
            && (! $role instanceof Role || ($account instanceof User ? $this->mayGiveRole($role) : $this->mayChangePermissionsOf($role)));
    }

    /**
     * The roles and the permissions of an account: not one's own, and not those of a superadmin.
     */
    private function mayChangeWhatHolds(User $account): bool
    {
        $person = $this->person();

        return ! $person instanceof User || ResolvingAuthorization::resolve(
            fn (): bool => ! $this->isSameAccount($person, $account) && ! $this->isSuperAdmin($account),
        );
    }

    private function mayWriteAccount(User $person, User $account, string $operation): bool
    {
        // The name of the anonymous account is the one a visitor acts with.
        $writes_preferences = $operation === 'update'
            && array_diff(array_keys($account->getDirty()), [...self::PREFERENCES, $account->getUpdatedAtColumn()]) === []
            && ! ($account->isDirty('name') && $account->isGuest());

        return ! $account->exists || $writes_preferences || $this->governsAccount($person, $account);
    }

    private function governsAccount(User $person, User $account): bool
    {
        if ($this->isSameAccount($person, $account)) {
            return true;
        }

        $key = $account->getKey();

        return (is_int($key) || is_string($key))
            && PermissionDecisionMemo::remember($person, self::questionAbout($key), fn (): bool => $this->compare($person, [$key])[$key] ?? false);
    }

    private function mayWriteTokensOf(User $person, PersonalAccessToken $token): bool
    {
        return ! self::isAccountType($token->getAttribute('tokenable_type')) || $this->mayWriteAccountOfKey($person, $token->getAttribute('tokenable_id'));
    }

    private function mayWriteAccountOfKey(User $person, mixed $key): bool
    {
        $account = $person->newQueryWithoutScopes()->find($key);

        return ! $account instanceof User || $this->governsAccount($person, $account);
    }

    /**
     * Which of the accounts hold nothing beyond what the person holds. The roles are read from their table and not from
     * the relation of the account: they are stored under the class that signs it in, and a parent class reads none.
     *
     * @param  list<int|string>  $keys
     * @return array<int|string, bool>
     */
    private function compare(User $person, array $keys): array
    {
        $ties = ModelHasRole::query()->whereIn('model_id', $keys)->get(['role_id', 'model_id', 'model_type'])
            ->filter(static fn (ModelHasRole $tie): bool => self::isAccountType($tie->getAttribute('model_type')));

        // In the bin too: a role comes back with what it held.
        $held_roles = Role::query()->withoutGlobalScopes()->with(['permissions', 'ancestors.permissions'])->whereKey($ties->pluck('role_id')->unique()->all())->get()
            ->filter(fn (Role $role): bool => $this->holdsAllOf($person, $role))
            ->modelKeys();

        $direct = Permission::query()->withoutGlobalScopes()
            ->join(config()->string('permission.table_names.model_has_permissions') . ' as held', 'held.permission_id', '=', (new Permission)->getQualifiedKeyName())
            ->whereIn('held.model_id', $keys)
            ->select((new Permission)->qualifyColumn('*'))->addSelect('held.model_id as held_by', 'held.model_type as held_as')->get()
            ->filter(static fn (Permission $permission): bool => self::isAccountType($permission->getAttribute('held_as')));
        $answers = [];

        foreach ($keys as $key) {
            $answers[$key] = PermissionDecisionMemo::remember($person, self::questionAbout($key), fn (): bool => $ties
                ->where('model_id', $key)->every(static fn (ModelHasRole $tie): bool => in_array($tie->getAttribute('role_id'), $held_roles, true))
                && $direct->where('held_by', $key)->every(fn (Permission $permission): bool => $this->authorization->userHolds($person, $permission->name, $permission->guard_name)));
        }

        return $answers;
    }

    private function mayWriteRole(User $person, Role $role, string $operation): bool
    {
        if ($this->isTheRoleOfTheSuperadmin($role)) {
            return false;
        }

        if (! $role->exists) {
            return $role->getAttribute('parent_id') === null;
        }

        return in_array($operation, ['delete', 'forceDelete', 'restore'], true)
            ? ! $this->isTheirs($person, $role) && $this->holdsAllOf($person, $role)
            : ! $role->isDirty(['name', 'guard_name', 'parent_id']);
    }

    private function holdsAllOf(User $person, Role $role): bool
    {
        return ! array_any([$role, ...$role->ancestors], $this->isTheRoleOfTheSuperadmin(...)) && $role->getAllPermissions()->every(
            fn (Permission $permission): bool => $this->authorization->userHolds($person, $permission->name, $permission->guard_name),
        );
    }

    /**
     * By its name now and in the database, on any guard, in any letter case: some databases do not tell them apart.
     */
    private function isTheRoleOfTheSuperadmin(Role $role): bool
    {
        $name = config('permission.roles.superadmin');

        return is_string($name) && array_any(
            [$role->getAttribute('name'), $role->getRawOriginal('name')],
            static fn (mixed $given): bool => is_string($given) && mb_strtolower(mb_trim($given)) === mb_strtolower($name),
        );
    }

    /**
     * Whether the person has the role, or one below it: also while it is in the bin, since it comes back to them.
     */
    private function isTheirs(User $person, Role $role): bool
    {
        return in_array($role->getKey(), $this->roleKeysOf($person), true);
    }

    /**
     * @return list<int|string>
     */
    private function permissionKeysOf(User $person): array
    {
        $held = self::keysOf($person->getDirectPermissions());

        foreach ($person->roles as $role) {
            array_push($held, ...self::keysOf($role->getAllPermissions()));
        }

        return array_values(array_unique($held));
    }

    /**
     * The roles of the person and those above them.
     *
     * @return list<int|string>
     */
    private function roleKeysOf(User $person): array
    {
        $keys = [];

        foreach ($person->roles()->withoutGlobalScopes()->get() as $role) {
            array_push($keys, ...self::keysOf([$role, ...$role->ancestors]));
        }

        return array_values(array_unique($keys));
    }

    /**
     * Whether the ACL, as it is or as it would be, narrows the rows of the person: one of their roles, or everybody
     * who holds a permission they hold.
     */
    private function narrows(ACL $acl, User $person): bool
    {
        $states = [[$acl->getAttribute('role_id'), $acl->getAttribute('permission_id')]];

        if ($acl->exists) {
            $states[] = [$acl->getRawOriginal('role_id'), $acl->getRawOriginal('permission_id')];
        }

        foreach ($states as [$role_key, $permission_key]) {
            if (is_int($role_key) || is_string($role_key)) {
                if (in_array((string) $role_key, array_map(strval(...), $this->roleKeysOf($person)), true)) {
                    return true;
                }

                continue;
            }

            $permission = Permission::query()->find($permission_key);

            if ($permission instanceof Permission && $this->authorization->userHolds($person, $permission->name, $permission->guard_name)) {
                return true;
            }
        }

        return false;
    }

    private function isSameAccount(User $person, User $account): bool
    {
        return $person->getTable() === $account->getTable() && $person->getKey() !== null && array_map(strval(...), self::keysOf([$person])) === array_map(strval(...), self::keysOf([$account]));
    }

    /**
     * Asked of the table and not of the relation: the roles of an account are stored under the class that signs it in,
     * and a parent class reads none.
     */
    private function isSuperAdmin(User $account): bool
    {
        if ($account->isSuperAdmin()) {
            return true;
        }

        $name = config('permission.roles.superadmin');
        $roles = Role::query()->withoutGlobalScopes()->where('name', $name)->pluck('id')->all();

        $types = ModelHasRole::query()->whereIn('role_id', $roles)->where('model_id', $account->getKey())->pluck('model_type')->all();

        return array_any($types, self::isAccountType(...));
    }
}
