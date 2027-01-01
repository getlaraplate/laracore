<?php

declare(strict_types=1);

use App\Models\User as AppUser;
use Filament\Actions\AttachAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Filament\Resources\CronJobs\CronJobResource;
use Laraplate\Core\Filament\Resources\Permissions\PermissionResource;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Resources\Users\Pages\EditUser;
use Laraplate\Core\Filament\Resources\Users\RelationManagers\ApiTokensRelationManager;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Filament\AttachableRolesRelationManager;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Unattended;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/*
 * The pages of the accounts, of the roles and of the permissions: what they offer and what they save, for who may write
 * these tables and is not the superadmin. The rules of the models are in PrivilegedWritesTest.
 */

const READ_TAGS = 'default.core_tags.select';
const WRITE_TAGS = 'default.core_tags.update';

function heldRole(string $name, string ...$permissions): Role
{
    return Unattended::run(static function () use ($name, $permissions): Role {
        $role = Role::findOrCreate($name, 'web');

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $role->fresh();
    });
}

function accountWith(Role ...$roles): AppUser
{
    return Unattended::run(static function () use ($roles): AppUser {
        $user = AppUser::query()->create([...User::factory()->raw(), 'name' => 'Before']);
        DB::table('users')->where('id', $user->getKey())->update(['lang' => null]);
        $user->assignRole(...$roles);

        return $user->fresh();
    });
}

function theRoleOfTheSuperadmin(): Role
{
    return heldRole((string) config('permission.roles.superadmin'));
}

/**
 * @return list<string>
 */
function rolesInTheTable(AppUser $user): array
{
    return DB::table('vend_model_has_roles')->join('vend_roles', 'vend_roles.id', '=', 'vend_model_has_roles.role_id')
        ->where('vend_model_has_roles.model_id', $user->getKey())->orderBy('vend_roles.name')->pluck('vend_roles.name')->all();
}

/**
 * @return list<string>
 */
function permissionsInTheTable(Role $role): array
{
    return DB::table('vend_role_has_permissions')->join('vend_permissions', 'vend_permissions.id', '=', 'vend_role_has_permissions.permission_id')
        ->where('vend_role_has_permissions.role_id', $role->getKey())->orderBy('vend_permissions.name')->pluck('vend_permissions.name')->all();
}

/**
 * @return array<string, list<string>>
 */
function errorsOf(TestResponse $answer): array
{
    return json_decode((string) $answer->json('components.0.snapshot'), true)['memo']['errors'] ?? [];
}

/**
 * @param  array<string, mixed>  $values
 */
function saveThroughThePage(string $url, array $values): TestResponse
{
    $page = BackofficeBrowser::open($url)->assertOk();

    return BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', $values);
}

it('gives and takes the roles whose permissions one holds', function (string $from): void {
    $low = heldRole('low', READ_TAGS);
    $other = heldRole('other');
    $user = accountWith($other);
    BackofficeBrowser::grant(BackofficeBrowser::signIn($user, 'select', 'update'), READ_TAGS);

    if ($from === 'page') {
        saveThroughThePage(UserResource::getUrl('edit', ['record' => $user]), ['data.name' => 'After', 'data.roles' => [$low->getKey()]])->assertOk();
    } else {
        $list = BackofficeBrowser::open(UserResource::getUrl())->assertOk();
        BackofficeBrowser::pressOnRow(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'edit', $user->getKey(), ['name' => 'After', 'roles' => [$low->getKey()]])->assertOk();
    }

    expect($user->fresh()->name)->toBe('After')
        ->and(rolesInTheTable($user))->toBe(['low']);
})->with(['page', 'list']);

it('refuses a save that gives or takes a role beyond what one holds, and writes none of it', function (string $from, Closure $roles): void {
    $high = heldRole('high', WRITE_TAGS);
    $below = heldRole('below_high');
    Unattended::run(static fn () => $below->forceFill(['parent_id' => $high->getKey()])->save());
    $kept = heldRole('kept', WRITE_TAGS);
    $user = accountWith($kept);
    $superadmin = theRoleOfTheSuperadmin();
    BackofficeBrowser::grant(BackofficeBrowser::signIn($user, 'select', 'update'), READ_TAGS);
    $roles = $roles($kept, $high, $below, $superadmin);

    if ($from === 'page') {
        $answer = saveThroughThePage(UserResource::getUrl('edit', ['record' => $user]), ['data.name' => 'After', 'data.roles' => $roles])->assertOk();

        expect(array_keys(errorsOf($answer))[0] ?? '')->toStartWith('data.roles');
    } else {
        $list = BackofficeBrowser::open(UserResource::getUrl())->assertOk();
        BackofficeBrowser::pressOnRow(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'edit', $user->getKey(), ['name' => 'After', 'roles' => $roles]);
    }

    expect($user->fresh()->name)->toBe('Before')
        ->and(rolesInTheTable($user))->toBe(['kept']);
})->with(['page', 'list'])->with([
    'the role of the superadmin' => [fn (Role $kept, Role $high, Role $below, Role $superadmin): array => [$kept->getKey(), $superadmin->getKey()]],
    'a role with more' => [fn (Role $kept, Role $high): array => [$kept->getKey(), $high->getKey()]],
    'a role with more above it' => [fn (Role $kept, Role $high, Role $below): array => [$kept->getKey(), $below->getKey()]],
    'a role taken' => [fn (): array => []],
]);

it('saves the data of an account whose roles are beyond what one holds, and leaves the roles', function (): void {
    $user = accountWith(heldRole('kept', WRITE_TAGS));
    BackofficeBrowser::signIn($user, 'select', 'update');

    $answer = saveThroughThePage(UserResource::getUrl('edit', ['record' => $user]), ['data.name' => 'After'])->assertOk();

    expect(errorsOf($answer))->toBe([])
        ->and($user->fresh()->name)->toBe('After')
        ->and(rolesInTheTable($user))->toBe(['kept']);
});

it('creates an account with the roles one may give, and with no other', function (): void {
    $low = heldRole('low', READ_TAGS);
    $superadmin = theRoleOfTheSuperadmin();
    BackofficeBrowser::grant(BackofficeBrowser::signIn(new User(), 'select', 'insert', 'update'), READ_TAGS);
    $make = static function (string $name, Role $role): TestResponse {
        $page = BackofficeBrowser::open(UserResource::getUrl('create'))->assertOk();

        return BackofficeBrowser::call(BackofficeBrowser::snapshot($page, '"savedDataHash"'), 'create', [
            'data.name' => $name, 'data.username' => $name, 'data.email' => $name . '@example.com', 'data.password' => 'Str0ng!Passw0rd', 'data.roles' => [$role->getKey()],
        ]);
    };

    $make('refused', $superadmin);
    $make('made', $low)->assertOk();

    expect(AppUser::query()->where('username', 'refused')->exists())->toBeFalse()
        ->and(rolesInTheTable(AppUser::query()->where('username', 'made')->sole()))->toBe(['low']);
});

it('does not change the roles of who is signed in', function (): void {
    $low = heldRole('low');
    $person = BackofficeBrowser::signIn(new User(), 'select', 'update');
    DB::table('users')->where('id', $person->getKey())->update(['lang' => null]);
    $before = rolesInTheTable($person);

    saveThroughThePage(UserResource::getUrl('edit', ['record' => $person]), ['data.name' => 'After', 'data.roles' => [$low->getKey()]])->assertOk();

    expect($person->fresh()->name)->toBe('After')
        ->and(rolesInTheTable($person))->toBe($before);
});

/**
 * The properties of the fields of the form that do not take a change.
 *
 * @return list<string>
 */
function closedFieldsOf(User $account): array
{
    $form = Livewire::test(EditUser::class, ['record' => $account->getKey()])->assertOk()->instance()->form;

    return collect($form->getFlatFields())->filter(static fn (Field $field): bool => $field->isDisabled())->keys()->sort()->values()->all();
}

it('writes of an account that holds more only its preferences, from every page and button', function (Closure $account): void {
    $account = $account();
    $row = static fn (): object => DB::table('users')->where('id', $account->getKey())->sole();
    BackofficeBrowser::grant(BackofficeBrowser::signIn($account, 'select', 'update', 'delete', 'restore', 'forceDelete'), 'default.users.lock', 'default.users.unlock', 'default.users.publish');
    $before = $row();
    $roles = rolesInTheTable($account);

    saveThroughThePage(UserResource::getUrl('edit', ['record' => $account]), [
        'data.name' => 'After', 'data.username' => 'after', 'data.email' => 'after@example.com', 'data.is_service_account' => true,
    ])->assertOk();

    expect($row()->name)->toBe('After')
        ->and(array_diff_key((array) $row(), ['name' => 1, 'updated_at' => 1]))->toEqual(array_diff_key((array) $before, ['name' => 1, 'updated_at' => 1]));

    $before = $row();
    $list = BackofficeBrowser::snapshot(BackofficeBrowser::open(UserResource::getUrl())->assertOk(), '"isTableReordering"');

    foreach (['delete', 'forceDelete', 'freeze', 'publish', 'unpublish'] as $action) {
        BackofficeBrowser::pressOnRow($list, $action, $account->getKey());
    }

    foreach (['delete', 'freeze'] as $action) {
        $asked = BackofficeBrowser::call($list, 'mountAction', ['selectedTableRecords' => [(string) $account->getKey()]], $action, [], ['table' => true, 'bulk' => true]);

        if ($asked->getStatusCode() === 200) {
            BackofficeBrowser::call(BackofficeBrowser::snapshot($asked), 'callMountedAction');
        }
    }

    expect($row())->toEqual($before)
        ->and(rolesInTheTable($account))->toBe($roles);

    Unattended::run(static fn () => $account->lock());
    $before = $row();
    BackofficeBrowser::pressOnRow($list, 'unfreeze', $account->getKey());

    expect($row())->toEqual($before);
})->with([
    'a superadmin' => [static fn (): AppUser => accountWith(theRoleOfTheSuperadmin())],
    'an account with more' => [static fn (): AppUser => accountWith(heldRole('more', WRITE_TAGS))],
]);

it('opens for a change the fields of an account the person may write', function (): void {
    $more = accountWith(heldRole('more', WRITE_TAGS));
    $plain = accountWith(heldRole('plain'));
    BackofficeBrowser::signIn($more, 'select', 'update');

    expect(closedFieldsOf($more))->toBe(['email', 'is_service_account', 'username'])
        ->and(closedFieldsOf($plain))->toBe([]);
});

it('locks and unlocks from the list an account within reach', function (): void {
    $account = accountWith(heldRole('plain'));
    BackofficeBrowser::grant(BackofficeBrowser::signIn($account, 'select'), 'default.users.lock', 'default.users.unlock');
    $list = BackofficeBrowser::snapshot(BackofficeBrowser::open(UserResource::getUrl())->assertOk(), '"isTableReordering"');

    BackofficeBrowser::pressOnRow($list, 'freeze', $account->getKey())->assertOk();
    expect($account->fresh()->isLocked())->toBeTrue();

    BackofficeBrowser::pressOnRow($list, 'unfreeze', $account->getKey())->assertOk();
    expect($account->fresh()->isLocked())->toBeFalse();
});

it('sends the link to choose a password to any account, for who may update the users', function (): void {
    Notification::fake();
    $account = accountWith(heldRole('more', WRITE_TAGS));
    BackofficeBrowser::signIn($account, 'select', 'update');
    $list = BackofficeBrowser::snapshot(BackofficeBrowser::open(UserResource::getUrl())->assertOk(), '"isTableReordering"');

    BackofficeBrowser::pressOnRow($list, 'reset_password', $account->getKey())->assertOk();

    Notification::assertSentTo($account, ResetPassword::class);
});

it('asks the same number of queries for a list of one account and of 25', function (): void {
    $asked = static function (int $accounts): int {
        Unattended::run(static function () use ($accounts): void {
            AppUser::query()->where('name', 'Before')->forceDelete();
            array_map(static fn (int $number): AppUser => accountWith(heldRole('list_' . $number % 3, WRITE_TAGS)), range(1, $accounts));
        });
        $list = BackofficeBrowser::snapshot(BackofficeBrowser::open(UserResource::getUrl())->assertOk(), '"isTableReordering"');
        $queries = [];
        DB::listen(static function (object $query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        BackofficeBrowser::call($list, 'loadTable')->assertOk();

        return count($queries);
    };
    BackofficeBrowser::grant(BackofficeBrowser::signIn(new User, 'select', 'insert', 'update', 'delete', 'restore', 'forceDelete'), READ_TAGS, 'default.users.lock', 'default.users.unlock');
    $asked(3);

    expect($asked(24))->toBe($asked(3));
});

it('tells in the profile that the account is locked, and keeps what was typed', function (): void {
    config(['core.locking.prevent_modifications' => true]);
    $person = BackofficeBrowser::signIn(new Role);
    $page = BackofficeBrowser::open(Filament::getPanel('admin')->getProfileUrl())->assertOk();
    DB::table('users')->where('id', $person->getKey())->update(['locked_at' => now()]);

    $answer = BackofficeBrowser::call(BackofficeBrowser::snapshot($page, '"currentPassword"'), 'save', ['data.name' => 'After'])->assertOk();

    expect($person->fresh()->name)->not->toBe('After')
        ->and(array_column(app(NotificationMailbox::class)->pull([(string) $answer->json('filamentNotificationBatch')]), 'title'))->toBe([__('app.locking.held.heading')]);
});

it('gives to a role and takes from it the permissions one holds', function (string $from): void {
    $role = heldRole('edited', READ_TAGS);
    BackofficeBrowser::grant(BackofficeBrowser::signIn($role, 'select', 'update'), READ_TAGS, WRITE_TAGS);
    $permissions = [Permission::findByName(WRITE_TAGS, 'web')->getKey()];

    if ($from === 'page') {
        saveThroughThePage(RoleResource::getUrl('edit', ['record' => $role]), ['data.description' => 'told', 'data.permissions' => $permissions])->assertOk();
    } else {
        $list = BackofficeBrowser::open(RoleResource::getUrl())->assertOk();
        BackofficeBrowser::pressOnRow(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'edit', $role->getKey(), ['description' => 'told', 'permissions' => $permissions])->assertOk();
    }

    expect($role->fresh()->description)->toBe('told')
        ->and(permissionsInTheTable($role))->toBe([WRITE_TAGS]);
})->with(['page', 'list']);

it('does not give a role what one does not hold', function (): void {
    $role = heldRole('edited', READ_TAGS);
    heldRole('another', WRITE_TAGS);
    BackofficeBrowser::grant(BackofficeBrowser::signIn($role, 'select', 'update'), READ_TAGS);
    $given = Permission::findByName(WRITE_TAGS, 'web')->getKey();

    $answer = saveThroughThePage(RoleResource::getUrl('edit', ['record' => $role]), ['data.description' => 'told', 'data.permissions' => [$given]])->assertOk();

    expect(array_keys(errorsOf($answer))[0] ?? '')->toStartWith('data.permissions')
        ->and($role->fresh()->description)->toBeNull()
        ->and(permissionsInTheTable($role))->toBe([READ_TAGS]);
});

it('leaves the permissions of a role of theirs, and of one that holds more, as they are', function (Closure $role): void {
    $person = BackofficeBrowser::grant($user = BackofficeBrowser::signIn(new Role(), 'select', 'update'), READ_TAGS);
    $role = $role($person);
    $before = permissionsInTheTable($role);

    saveThroughThePage(RoleResource::getUrl('edit', ['record' => $role]), ['data.description' => 'told', 'data.permissions' => []])->assertOk();

    expect($role->fresh()->description)->toBe('told')
        ->and(permissionsInTheTable($role))->toBe($before)->not->toBe([]);
})->with([
    'their own' => [fn (Role $own): Role => $own],
    'with more' => [fn (): Role => heldRole('more', WRITE_TAGS)],
]);

it('leaves the name and the guard of a role and of a permission to the superadmin', function (string $resource, Closure $record, string $name): void {
    $record = $record();
    BackofficeBrowser::signIn($record, 'select', 'update');

    saveThroughThePage($resource::getUrl('edit', ['record' => $record]), ['data.name' => $name, 'data.guard_name' => 'api', 'data.description' => 'told'])->assertOk();

    expect($record->fresh()->only(['name', 'guard_name', 'description']))->toBe([...$record->only(['name', 'guard_name']), 'description' => 'told']);
})->with([
    'a role' => [RoleResource::class, fn (): Role => heldRole('edited'), 'renamed'],
    'a permission' => [PermissionResource::class, fn (): Permission => Permission::findOrCreate('default.core_tags.lock', 'web'), 'default.core_tags.approve'],
]);

it('closes the page of the role of the superadmin', function (): void {
    $role = theRoleOfTheSuperadmin();
    BackofficeBrowser::signIn($role, 'select', 'update', 'delete');

    BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertForbidden();
});

it('ties from a relation manager only a role within reach', function (): void {
    $user = accountWith();
    $superadmin = theRoleOfTheSuperadmin();
    BackofficeBrowser::grant(BackofficeBrowser::signIn($user, 'select', 'update'), PermissionName::forModel(new Role(), 'select'));
    Filament::bootCurrentPanel();

    Livewire::test(AttachableRolesRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
        ->call('mountAction', AttachAction::getDefaultName(), [], ['table' => true])
        ->set('mountedActions.0.data.recordId', $superadmin->getKey())
        ->call('callMountedAction');

    expect(rolesInTheTable($user))->toBe([]);
});

it('writes the commands of the scheduler for the superadmin alone', function (): void {
    $job = CronJob::factory()->create(['command' => 'inspire', 'is_active' => true]);
    $user = BackofficeBrowser::signIn($job, 'select', 'insert', 'update', 'delete', 'restore', 'forceDelete');

    $list = BackofficeBrowser::open(CronJobResource::getUrl())->assertOk();
    BackofficeBrowser::open(CronJobResource::getUrl('create'))->assertForbidden();
    BackofficeBrowser::open(CronJobResource::getUrl('edit', ['record' => $job]))->assertForbidden();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'updateTableColumnState', [], 'is_active', (string) $job->getKey(), false);

    expect((bool) $job->fresh()->is_active)->toBeTrue();

    Unattended::run(static fn () => $user->syncRoles(theRoleOfTheSuperadmin()));

    BackofficeBrowser::open(CronJobResource::getUrl('create'))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'updateTableColumnState', [], 'is_active', (string) $job->getKey(), false)->assertOk();

    expect((bool) $job->fresh()->is_active)->toBeFalse();
});

it('issues and revokes the tokens of a service account for who holds all it holds', function (): void {
    $role = Unattended::run(static fn (): Role => Role::findOrCreate('service', 'api')->givePermissionTo(
        Permission::findOrCreate(READ_TAGS, 'api'),
        Permission::findOrCreate(WRITE_TAGS, 'api'),
    ));
    $account = Unattended::run(static function () use ($role): AppUser {
        $account = AppUser::query()->create([...User::factory()->raw(), 'is_service_account' => true]);
        $account->assignRole($role);

        return $account->fresh();
    });
    $person = BackofficeBrowser::signIn($account, 'select', 'update');
    $give = static function (string $permission) use ($person): void {
        Unattended::run(static fn () => $person->assignRole(Role::findOrCreate('api_' . $permission, 'api')->givePermissionTo(Permission::findByName($permission, 'api'))));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Once::flush();
    };

    $give(READ_TAGS);
    expect(ApiTokensRelationManager::canViewForRecord($account, EditUser::class))->toBeFalse();
    Livewire::test(ApiTokensRelationManager::class, ['ownerRecord' => $account, 'pageClass' => EditUser::class])->assertForbidden();

    $give(WRITE_TAGS);
    expect(ApiTokensRelationManager::canViewForRecord($account, EditUser::class))->toBeTrue();
    Livewire::test(ApiTokensRelationManager::class, ['ownerRecord' => $account, 'pageClass' => EditUser::class])
        ->callTableAction('issue', data: ['name' => 'a', 'abilities' => [WRITE_TAGS]]);

    expect(PersonalAccessToken::query()->sole()->abilities)->toBe([WRITE_TAGS]);
});
