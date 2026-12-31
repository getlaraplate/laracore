<?php

declare(strict_types=1);

use Filament\Actions\AttachAction;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Filament\RelationManagers\MediaRelationManager;
use Laraplate\Core\Filament\Resources\CronJobs\Pages\ListCronJobs;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Resources\Users\Pages\EditUser;
use Laraplate\Core\Filament\Resources\Users\Pages\ListUsers;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Pivot\ModelHasRole;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Filament\AttachableRolesRelationManager;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Livewire\Livewire;

/**
 * What a save of the backoffice writes: all of it or nothing, and never more than the user may write.
 */
function superadminRole(): Role
{
    return Role::findOrCreate((string) config('permission.roles.superadmin'), 'web');
}

/**
 * @return list<string>
 */
function roleNamesOf(int|string $user_id): array
{
    return DB::table('vend_model_has_roles')
        ->join('vend_roles', 'vend_roles.id', '=', 'vend_model_has_roles.role_id')
        ->where('vend_model_has_roles.model_id', $user_id)
        ->orderBy('vend_roles.name')
        ->pluck('vend_roles.name')
        ->all();
}

/**
 * @return list<string>
 */
function permissionNamesOf(Role $role): array
{
    return DB::table('vend_role_has_permissions')
        ->join('vend_permissions', 'vend_permissions.id', '=', 'vend_role_has_permissions.permission_id')
        ->where('vend_role_has_permissions.role_id', $role->getKey())
        ->pluck('vend_permissions.name')
        ->all();
}

/**
 * What an answer of the page tells the user.
 *
 * @return list<array{title: string|null, body: string|null}>
 */
function notificationsOf(TestResponse $answer): array
{
    $batch = $answer->json('filamentNotificationBatch');
    $notifications = is_string($batch) ? app(NotificationMailbox::class)->pull([$batch]) : [];

    return array_map(static fn (array $notification): array => ['title' => $notification['title'], 'body' => $notification['body']], array_values($notifications));
}

function editedUser(): App\Models\User
{
    $user = App\Models\User::query()->create([...User::factory()->raw(), 'name' => 'Before']);
    DB::table('users')->where('id', $user->getKey())->update(['lang' => null]);

    return $user;
}

function editedRole(): Role
{
    $role = Role::factory()->create(['name' => 'edited', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('default.core_tags.select', 'web'));

    return $role;
}

function becomeSuperadmin(User $user): void
{
    $user->syncRoles(superadminRole());
}

it('saves the data of a user and not the roles, for who is not the superadmin', function (): void {
    $superadmin = superadminRole();
    BackofficeBrowser::signIn(new User(), 'select', 'insert', 'update');
    $user = editedUser();
    $user->assignRole(Role::findOrCreate('kept', 'web'));

    $page = BackofficeBrowser::open(UserResource::getUrl('edit', ['record' => $user]))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', ['data.name' => 'After', 'data.roles' => [$superadmin->getKey()]])->assertOk();

    expect(DB::table('users')->where('id', $user->getKey())->value('name'))->toBe('After')
        ->and(roleNamesOf($user->getKey()))->toBe(['kept']);
});

it('saves from the list the data of a user and not the roles, for who is not the superadmin', function (): void {
    $superadmin = superadminRole();
    BackofficeBrowser::signIn(new User(), 'select', 'update');
    $user = editedUser();

    $list = BackofficeBrowser::open(UserResource::getUrl())->assertOk();
    BackofficeBrowser::pressOnRow(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'edit', $user->getKey(), ['name' => 'After', 'roles' => [$superadmin->getKey()]])->assertOk();

    expect(DB::table('users')->where('id', $user->getKey())->value('name'))->toBe('After')
        ->and(roleNamesOf($user->getKey()))->toBe([]);
});

it('creates a user without roles, for who is not the superadmin', function (): void {
    $superadmin = superadminRole();
    BackofficeBrowser::signIn(new User(), 'select', 'insert');

    $page = BackofficeBrowser::open(UserResource::getUrl('create'))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($page, '"savedDataHash"'), 'create', [
        'data.name' => 'Made', 'data.username' => 'made', 'data.email' => 'made@example.com', 'data.password' => 'Str0ng!Passw0rd', 'data.roles' => [$superadmin->getKey()],
    ])->assertOk();

    $id = DB::table('users')->where('username', 'made')->value('id');
    expect($id)->not->toBeNull()
        ->and(roleNamesOf($id))->toBe([]);
});

it('saves the data of a role and not its permissions, for who is not the superadmin', function (): void {
    $role = editedRole();
    BackofficeBrowser::signIn($role, 'select', 'update');
    $other = Permission::findOrCreate('default.core_tags.update', 'web');

    $page = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', ['data.description' => 'told', 'data.permissions' => [$other->getKey()]])->assertOk();

    expect(DB::table('vend_roles')->where('id', $role->getKey())->value('description'))->toBe('told')
        ->and(permissionNamesOf($role))->toBe(['default.core_tags.select']);
});

it('saves the roles of a user and the permissions of a role for the superadmin', function (): void {
    $role = editedRole();
    $user = editedUser();
    becomeSuperadmin(BackofficeBrowser::signIn($role));
    $other = Permission::findOrCreate('default.core_tags.update', 'web');

    $page = BackofficeBrowser::open(UserResource::getUrl('edit', ['record' => $user]))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', ['data.roles' => [$role->getKey()]])->assertOk();
    $page = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', ['data.permissions' => [$other->getKey()]])->assertOk();

    expect(roleNamesOf($user->getKey()))->toBe(['edited'])
        ->and(permissionNamesOf($role))->toBe(['default.core_tags.update']);
});

it('writes nothing of a save refused by the lock, and says who holds the record', function (): void {
    $role = editedRole();
    becomeSuperadmin(BackofficeBrowser::signIn($role));
    $other = Permission::findOrCreate('default.core_tags.update', 'web');
    $page = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();
    DB::table('vend_roles')->where('id', $role->getKey())->update(['locked_at' => now(), 'locked_user_id' => null, 'locked_until' => null]);

    $answer = BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', ['data.name' => 'renamed', 'data.permissions' => [$other->getKey()]])->assertOk();

    expect(DB::table('vend_roles')->where('id', $role->getKey())->value('name'))->toBe('edited')
        ->and(permissionNamesOf($role))->toBe(['default.core_tags.select'])
        ->and(notificationsOf($answer))->toBe([['title' => __('app.locking.held.heading'), 'body' => __('app.locking.held.frozen')]])
        // What was typed stays in the form.
        ->and($answer->json('components.0.snapshot'))->toContain('renamed');
});

it('writes nothing of an edit from the list refused by the lock, and says who holds the record', function (): void {
    $role = editedRole();
    becomeSuperadmin(BackofficeBrowser::signIn($role));
    $other = Permission::findOrCreate('default.core_tags.update', 'web');
    $list = BackofficeBrowser::open(RoleResource::getUrl())->assertOk();
    DB::table('vend_roles')->where('id', $role->getKey())->update(['locked_at' => now(), 'locked_user_id' => null, 'locked_until' => null]);

    $answer = BackofficeBrowser::pressOnRow(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'edit', $role->getKey(), ['name' => 'renamed', 'permissions' => [$other->getKey()]])->assertOk();

    expect(DB::table('vend_roles')->where('id', $role->getKey())->value('name'))->toBe('edited')
        ->and(permissionNamesOf($role))->toBe(['default.core_tags.select'])
        ->and(notificationsOf($answer))->toBe([['title' => __('app.locking.held.heading'), 'body' => __('app.locking.held.frozen')]]);
});

it('writes nothing of a save refused by the rules of the model, and shows the reason at its field', function (): void {
    $role = editedRole();
    becomeSuperadmin(BackofficeBrowser::signIn($role));
    $other = Permission::findOrCreate('default.core_tags.update', 'web');
    $page = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();
    Role::updating(static fn () => throw ValidationException::withMessages(['name' => 'Refused by the model', 'parent_id' => 'A column the form does not show']));

    $answer = BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', ['data.name' => 'renamed', 'data.permissions' => [$other->getKey()]])->assertOk();

    expect(DB::table('vend_roles')->where('id', $role->getKey())->value('name'))->toBe('edited')
        ->and(permissionNamesOf($role))->toBe(['default.core_tags.select'])
        ->and(json_decode((string) $answer->json('components.0.snapshot'), true)['memo']['errors'])->toBe(['data.name' => ['Refused by the model']])
        ->and(notificationsOf($answer))->toBe([['title' => __('app.messages.saveFailed'), 'body' => 'A column the form does not show']]);
});

it('writes nothing of a creation refused by the rules of the model, and shows the reason at its field', function (): void {
    $role = editedRole();
    becomeSuperadmin(BackofficeBrowser::signIn($role));
    $page = BackofficeBrowser::open(UserResource::getUrl('create'))->assertOk();
    App\Models\User::creating(static fn () => throw ValidationException::withMessages(['username' => 'Refused by the model']));

    $answer = BackofficeBrowser::call(BackofficeBrowser::snapshot($page, '"savedDataHash"'), 'create', [
        'data.name' => 'Made', 'data.username' => 'made', 'data.email' => 'made@example.com', 'data.password' => 'Str0ng!Passw0rd', 'data.roles' => [$role->getKey()],
    ])->assertOk();

    expect(DB::table('users')->where('username', 'made')->exists())->toBeFalse()
        ->and(json_decode((string) $answer->json('components.0.snapshot'), true)['memo']['errors'])->toBe(['data.username' => ['Refused by the model']]);
});

it('leaves no new record behind a creation that fails after its first write', function (): void {
    Exceptions::fake();
    $role = editedRole();
    becomeSuperadmin(BackofficeBrowser::signIn($role));
    $page = BackofficeBrowser::open(UserResource::getUrl('create'))->assertOk();
    ModelHasRole::creating(static fn () => throw new RuntimeException('The roles cannot be written'));

    BackofficeBrowser::call(BackofficeBrowser::snapshot($page, '"savedDataHash"'), 'create', [
        'data.name' => 'Made', 'data.username' => 'made', 'data.email' => 'made@example.com', 'data.password' => 'Str0ng!Passw0rd', 'data.roles' => [$role->getKey()],
    ])->assertServerError();

    expect(DB::table('users')->where('username', 'made')->exists())->toBeFalse();
});

it('curates the media of a record for who may update the record', function (array $operations, bool $written): void {
    $user = editedUser();
    BackofficeBrowser::signIn(new User(), 'select', ...$operations);
    $media = new Media();
    $media->forceFill([
        'collection_name' => 'default', 'name' => 'photo', 'file_name' => 'photo.jpg', 'mime_type' => 'image/jpeg', 'disk' => 'public', 'size' => 1,
        'model_type' => App\Models\User::class, 'model_id' => $user->getKey(), 'custom_properties' => [], 'manipulations' => [], 'generated_conversions' => [], 'responsive_images' => [],
    ])->saveQuietly();
    App\Models\User::resolveRelationUsing('media', static fn (User $owner) => $owner->morphMany(Media::class, 'model'));

    $manager = Livewire::test(MediaRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])->assertSuccessful()->loadTable();
    $manager->call('mountAction', EditAction::getDefaultName(), [], ['table' => true, 'recordKey' => (string) $media->getKey()])
        ->set('mountedActions.0.data.description', 'A lighthouse')
        ->call('callMountedAction');

    expect($media->fresh()->custom_properties['description'] ?? null)->toBe($written ? 'A lighthouse' : null);
})->with([
    'without update' => [['insert', 'delete'], false],
    'with update' => [['update'], true],
]);

it('ties a record to its owner for who may update the owner', function (array $operations, bool $tied): void {
    $user = editedUser();
    BackofficeBrowser::signIn(new User(), 'select', ...$operations);
    BackofficeBrowser::grant(auth()->user(), PermissionName::forModel(new Role(), 'select'), PermissionName::forModel(new Role(), 'update'));
    $role = Role::findOrCreate('tied', 'web');
    Filament::bootCurrentPanel();

    Livewire::test(AttachableRolesRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])
        ->call('mountAction', AttachAction::getDefaultName(), [], ['table' => true])
        ->set('mountedActions.0.data.recordId', $role->getKey())
        ->call('callMountedAction');

    expect(roleNamesOf($user->getKey()))->toBe($tied ? ['tied'] : []);
})->with([
    'without update' => [['insert', 'delete'], false],
    'with update' => [['update'], true],
]);

it('offers the actions that act on a record to who may update it', function (string $page, Closure $record, string $action, array $operations, bool $offered): void {
    $record = $record();
    BackofficeBrowser::signIn($record, 'select', ...$operations);

    $list = Livewire::test($page)->loadTable();
    $button = TestAction::make($action)->table($record);
    $offered ? $list->assertActionVisible($button) : $list->assertActionHidden($button);
})->with([
    'reset of the password' => [ListUsers::class, fn () => editedUser(), 'reset_password'],
    'run of a cron job' => [ListCronJobs::class, fn () => CronJob::factory()->create(), 'run'],
])->with([
    'without update' => [['delete'], false],
    'with update' => [['update'], true],
]);

it('acts on the selected rows only with the permission of the button', function (array $operations, bool $deleted): void {
    $role = Role::factory()->create(['guard_name' => 'web']);
    BackofficeBrowser::signIn($role, 'select', ...$operations);
    $list = BackofficeBrowser::open(RoleResource::getUrl())->assertOk();

    $asked = BackofficeBrowser::call(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'mountAction', ['selectedTableRecords' => [(string) $role->getKey()]], 'delete', [], ['table' => true, 'bulk' => true]);

    if ($asked->getStatusCode() === 200) {
        BackofficeBrowser::call(BackofficeBrowser::snapshot($asked), 'callMountedAction');
    }

    expect(DB::table('vend_roles')->where('id', $role->getKey())->whereNotNull('deleted_at')->exists())->toBe($deleted);
})->with([
    'without delete' => [['update'], false],
    'with delete' => [['delete'], true],
]);
