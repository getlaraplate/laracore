<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Once;
use Laraplate\Core\Casts\FieldType;
use Laraplate\Core\Contracts\ISoftDeletableModel;
use Laraplate\Core\Filament\Resources\ACLS\Pages\EditACL;
use Laraplate\Core\Filament\Resources\CronJobs\CronJobResource;
use Laraplate\Core\Filament\Resources\Fields\Pages\EditField;
use Laraplate\Core\Filament\Resources\Fields\Pages\ListFields;
use Laraplate\Core\Filament\Resources\Media\Pages\ViewMedia;
use Laraplate\Core\Filament\Resources\Roles\Pages\EditRole;
use Laraplate\Core\Filament\Resources\Roles\Pages\ListRoles;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Resources\Settings\Pages\EditSetting;
use Laraplate\Core\Filament\Resources\Tags\Pages\EditTag;
use Laraplate\Core\Filament\Resources\Users\Pages\EditUser;
use Laraplate\Core\Filament\Resources\Users\Pages\ListUsers;
use Laraplate\Core\Filament\Resources\Users\RelationManagers\ApiTokensRelationManager;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Filament\EditRoleWithHiddenSave;
use Laraplate\Core\Tests\Stubs\Filament\EditUserWithPlainRelations;
use Laraplate\Core\Tests\Stubs\Filament\RecordRefusingPolicy;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\DeletedRecordPagesAudit;
use Laraplate\Core\Tests\Support\Unattended;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
});

function deletedField(): Field
{
    $field = new Field();
    $field->forceFill(['name' => 'deleted_' . uniqid(), 'type' => FieldType::Text, 'options' => [], 'is_slug' => false, 'is_active' => true])->save();

    return binned($field);
}

function deletedAcl(): ACL
{
    $acl = new ACL();
    $acl->setSkipValidation(true);
    $acl->forceFill(['permission_id' => Permission::findOrCreate('default.core_fields.select', 'web')->getKey(), 'unrestricted' => true, 'priority' => 1, 'is_active' => true])->save();

    return binned($acl);
}

function deletedMedia(): Media
{
    $media = new Media();
    $media->forceFill([
        'collection_name' => 'default', 'name' => 'binned', 'file_name' => 'binned.pdf', 'mime_type' => 'application/pdf', 'disk' => 'public', 'size' => 1,
        'model_type' => User::class, 'model_id' => 1, 'custom_properties' => [], 'manipulations' => [], 'generated_conversions' => [], 'responsive_images' => [],
    ])->saveQuietly();

    return binned($media);
}

/**
 * Moves a record to the bin with the query, so nothing but the bin is under test.
 *
 * @template TRecord of Model
 *
 * @param  TRecord  $record
 * @return TRecord
 */
function binned(Model $record): Model
{
    DB::table($record->getTable())->where($record->getKeyName(), $record->getKey())->update(['deleted_at' => now()]);

    return $record;
}

function signInSuperadmin(Model $model): User
{
    $user = BackofficeBrowser::signIn($model);
    Unattended::run(static fn () => $user->assignRole(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));

    return $user;
}

function colleague(string $name = 'A colleague'): User
{
    return Unattended::run(static fn (): User => User::factory()->create(['name' => $name]));
}

function isInTheBin(Model $record): bool
{
    return DB::table($record->getTable())->where($record->getKeyName(), $record->getKey())->whereNotNull('deleted_at')->exists();
}

dataset('record pages', [
    'field' => [EditField::class, fn (): Model => deletedField()],
    'acl' => [EditACL::class, fn (): Model => deletedAcl()],
    'role' => [EditRole::class, fn (): Model => binned(Role::factory()->create())],
    'user' => [EditUser::class, fn (): Model => binned(User::factory()->create())],
    'setting' => [EditSetting::class, fn (): Model => binned(Setting::factory()->create())],
    'media' => [ViewMedia::class, fn (): Model => deletedMedia()],
    'tag' => [EditTag::class, fn (): Model => binned(Tag::factory()->create())],
]);

it('opens the page of a deleted record to who may restore it', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'restore');

    $component = Livewire::test($page, ['record' => $record->getKey()])->assertSuccessful();

    if ($page !== EditSetting::class) {
        $component->assertActionHidden('forceDelete');
    }
})->with('record pages');

it('does not find a deleted record for who may neither restore nor delete it for good', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'insert', 'update', 'delete');

    Livewire::test($page, ['record' => $record->getKey()])->assertNotFound();
})->with('record pages');

it('offers and runs the restore for who may restore', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'restore');

    Livewire::test($page, ['record' => $record->getKey()])
        ->assertActionVisible('restore')
        ->callAction('restore');

    expect(isInTheBin($record))->toBeFalse();
})->with('record pages');

it('offers and runs the delete for good for who may do it, and not the restore', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'forceDelete');

    Livewire::test($page, ['record' => $record->getKey()])
        ->assertActionVisible('forceDelete')
        ->assertActionHidden('restore')
        ->callAction('forceDelete')
        ->assertRedirect($page::getResource()::getUrl('index'));

    expect(DB::table($record->getTable())->where('id', $record->getKey())->exists())->toBeFalse();
})->with([
    'field' => [EditField::class, fn (): Model => deletedField()],
    'acl' => [EditACL::class, fn (): Model => deletedAcl()],
    'role' => [EditRole::class, fn (): Model => binned(Role::factory()->create())],
    'user' => [EditUser::class, fn (): Model => binned(User::factory()->create())],
    'media' => [ViewMedia::class, fn (): Model => deletedMedia()],
    'tag' => [EditTag::class, fn (): Model => binned(Tag::factory()->create())],
]);

it('restores a deleted setting, which nobody deletes for good from the panel', function (): void {
    $setting = binned(Setting::factory()->create());
    BackofficeBrowser::signIn($setting, 'select', 'update', 'restore', 'delete', 'forceDelete');

    Livewire::test(EditSetting::class, ['record' => $setting->getKey()])
        ->assertActionVisible('restore')
        ->assertActionDoesNotExist('forceDelete')
        ->callAction('restore');

    expect(isInTheBin($setting))->toBeFalse();
});

it('does not open a deleted setting for the permission to delete it for good alone', function (): void {
    $setting = binned(Setting::factory()->create());
    BackofficeBrowser::signIn($setting, 'select', 'delete', 'forceDelete');

    Livewire::test(EditSetting::class, ['record' => $setting->getKey()])->assertNotFound();
});

it('keeps the page of a record out of the bin open to who may neither restore nor delete for good', function (): void {
    $field = deletedField();
    DB::table($field->getTable())->where('id', $field->getKey())->update(['deleted_at' => null]);
    BackofficeBrowser::signIn($field, 'select', 'update');

    Livewire::test(EditField::class, ['record' => $field->getKey()])
        ->assertSuccessful()
        ->assertActionHidden('restore')
        ->assertActionHidden('forceDelete');
});

it('keeps deleted records out of the list until its filter asks for them', function (): void {
    $deleted = deletedField();
    $kept = deletedField();
    DB::table($kept->getTable())->where('id', $kept->getKey())->update(['deleted_at' => null]);
    BackofficeBrowser::signIn($deleted, 'select', 'restore', 'forceDelete');

    Livewire::test(ListFields::class)
        ->loadTable()
        ->assertCanSeeTableRecords([$kept])
        ->assertCanNotSeeTableRecords([$deleted])
        ->filterTable('deleted_at', 'only')
        ->assertCanSeeTableRecords([$deleted])
        ->assertCanNotSeeTableRecords([$kept]);
});

it('resolves a deleted cron job for the superadmin, and not for the others', function (): void {
    $cron_job = binned(CronJob::factory()->create());

    BackofficeBrowser::signIn($cron_job, 'select', 'update');
    expect(CronJobResource::resolveRecordRouteBinding($cron_job->getKey()))->toBeNull();

    BackofficeBrowser::signIn($cron_job, 'select', 'forceDelete');
    expect(CronJobResource::resolveRecordRouteBinding($cron_job->getKey()))->toBeNull();

    // The jobs of the scheduler are the superadmin's.
    signInSuperadmin($cron_job);
    expect(CronJobResource::resolveRecordRouteBinding($cron_job->getKey())?->is($cron_job))->toBeTrue();
});

/**
 * @return list<string>
 */
function webPermissionIds(): array
{
    return Permission::query()->where('guard_name', 'web')->pluck('id')->map(strval(...))->all();
}

function permissionsWrittenFor(Model $role): int
{
    return DB::table(config('permission.table_names.role_has_permissions'))->where('role_id', $role->getKey())->count();
}

it('writes nothing from the page of a deleted role but its restore, through the panel', function (array $updates): void {
    $role = binned(Role::factory()->create());
    $before = (array) DB::table($role->getTable())->where('id', $role->getKey())->first();
    BackofficeBrowser::signIn($role, 'select', 'update', 'restore');

    $opened = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin'))->assertOk();
    $refused = BackofficeBrowser::call(BackofficeBrowser::snapshot($opened), 'save', ['data.permissions' => webPermissionIds(), 'record_is_read_only' => false, ...$updates]);

    expect($refused->getStatusCode())->toBe(403)
        ->and(permissionsWrittenFor($role))->toBe(0)
        ->and((array) DB::table($role->getTable())->where('id', $role->getKey())->first())->toBe($before);
})->with([
    'only its permissions changed' => [[]],
    'its name changed too' => [['data.name' => 'renamed_in_the_bin']],
]);

it('gives a deleted account no role from its page, through the panel', function (): void {
    $user = binned(User::factory()->create());
    $super_admin = Role::findOrCreate((string) config('permission.roles.superadmin'), 'web');
    BackofficeBrowser::signIn($user, 'select', 'update', 'forceDelete');

    $opened = BackofficeBrowser::open(UserResource::getUrl('edit', ['record' => $user->getKey()], panel: 'admin'))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($opened), 'save', ['data.roles' => [(string) $super_admin->getKey()]])->assertForbidden();

    expect(DB::table(config('permission.table_names.model_has_roles'))->where('model_id', $user->getKey())->exists())->toBeFalse();
});

it('edits a restored role from the page that restored it, through the panel', function (): void {
    $role = binned(Role::factory()->create());
    signInSuperadmin($role);

    $opened = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin'))->assertOk();
    $restored = BackofficeBrowser::press(BackofficeBrowser::snapshot($opened), 'restore')->assertOk();

    expect(isInTheBin($role))->toBeFalse();

    BackofficeBrowser::call(BackofficeBrowser::snapshot($restored), 'save', ['data.name' => 'renamed_after_restore', 'data.permissions' => webPermissionIds()])->assertOk();

    expect(DB::table($role->getTable())->where('id', $role->getKey())->value('name'))->toBe('renamed_after_restore')
        ->and(permissionsWrittenFor($role))->toBe(count(webPermissionIds()));
});

it('deletes a deleted role for good through the panel', function (): void {
    $role = binned(Role::factory()->create());
    BackofficeBrowser::signIn($role, 'select', 'forceDelete');

    $opened = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin'))->assertOk();
    BackofficeBrowser::press(BackofficeBrowser::snapshot($opened), 'forceDelete')->assertOk();

    expect(DB::table($role->getTable())->where('id', $role->getKey())->exists())->toBeFalse();
});

it('does not find a deleted role through the panel for who may neither restore nor delete it for good', function (): void {
    $role = binned(Role::factory()->create());
    BackofficeBrowser::signIn($role, 'select', 'insert', 'update', 'delete');

    BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin'))->assertNotFound();
});

it('refuses the save of a deleted record from its page and shows its form disabled', function (string $page, Model $record): void {
    BackofficeBrowser::signIn($record, 'select', 'update', 'restore', 'forceDelete');
    $before = (array) DB::table($record->getTable())->where('id', $record->getKey())->first();

    $component = Livewire::test($page, ['record' => $record->getKey()])->assertSuccessful();
    $save = TestAction::make('save')->schemaComponent('form-actions', schema: 'content');

    expect($component->instance()->getSchema('form')->isDisabled())->toBeTrue();
    $component->assertDontSee(__('filament-panels::resources/pages/edit-record.form.actions.save.label'))->assertActionDoesNotExist($save)->call('save')->assertForbidden();

    // Opening the page takes no lease either.
    expect((array) DB::table($record->getTable())->where('id', $record->getKey())->first())->toBe($before);
})->with([
    'field' => [EditField::class, fn (): Model => deletedField()],
    'acl' => [EditACL::class, fn (): Model => deletedAcl()],
    'role' => [EditRole::class, fn (): Model => binned(Role::factory()->create())],
    'user' => [EditUser::class, fn (): Model => binned(User::factory()->create())],
    'setting' => [EditSetting::class, fn (): Model => binned(Setting::factory()->create())],
    'tag' => [EditTag::class, fn (): Model => binned(Tag::factory()->create())],
]);

it('gives the form back after a restore, with the lease of an opened page', function (): void {
    $role = binned(Role::factory()->create());
    BackofficeBrowser::signIn($role, 'select', 'update', 'delete', 'restore');

    $component = Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->callAction('restore')
        ->assertDispatched('deleted-record-restored')
        ->assertSee(__('filament-panels::resources/pages/edit-record.form.actions.save.label'))
        ->assertActionVisible(TestAction::make('save')->schemaComponent('form-actions', schema: 'content'))
        ->assertActionVisible('delete');

    expect($component->instance()->getSchema('form')->isDisabled())->toBeFalse()
        ->and($role->fresh()->isLocked())->toBeTrue();
});

it('shows the tokens of a deleted service account and neither issues nor revokes one', function (): void {
    $account = App\Models\User::query()->findOrFail(User::factory()->serviceAccount()->create()->getKey());
    $token = $account->createToken('edge agent')->accessToken;
    binned($account);
    BackofficeBrowser::signIn($account, 'select', 'update', 'restore');

    $owner = App\Models\User::query()->withoutGlobalScopes()->findOrFail($account->getKey());
    $component = Livewire::test(ApiTokensRelationManager::class, ['ownerRecord' => $owner, 'pageClass' => EditUser::class])
        ->loadTable()
        ->assertCanSeeTableRecords([$token])
        ->assertActionHidden(TestAction::make('issue')->table())
        ->assertActionHidden(TestAction::make('revoke')->table($token))
        ->call('mountAction', 'revoke', [], ['table' => true, 'recordKey' => (string) $token->getKey()])
        ->call('callMountedAction');

    expect(PersonalAccessToken::query()->whereKey($token->getKey())->exists())->toBeTrue();

    // The same tab after the page has restored the account.
    DB::table($account->getTable())->where('id', $account->getKey())->update(['deleted_at' => null]);
    $component->dispatch('deleted-record-restored')
        ->assertActionVisible(TestAction::make('issue')->table())
        ->callAction(TestAction::make('revoke')->table($token));

    expect(PersonalAccessToken::query()->whereKey($token->getKey())->exists())->toBeFalse();
});

it('leaves out of the page of a deleted record the relation managers that are not read-only there, until the restore', function (): void {
    $user = binned(User::factory()->create());
    BackofficeBrowser::grant(BackofficeBrowser::signIn($user, 'select', 'update', 'restore'), PermissionName::forModel(new Role(), 'select'));

    $component = Livewire::test(EditUserWithPlainRelations::class, ['record' => $user->getKey()])->assertSuccessful();
    expect(array_keys($component->instance()->getCachedRelationManagers()))->toBe(['tokens']);

    $component->callAction('restore');
    expect(array_keys($component->instance()->getCachedRelationManagers()))->toBe(['tokens', 'plain', 'group']);
});

it('says who may be on the page of a deleted record, and leaves a live one as it was', function (): void {
    $deleted = binned(Role::factory()->create());
    $live = Role::factory()->create();
    $answers = static function (string ...$operations) use ($deleted, $live): array {
        BackofficeBrowser::signIn($deleted, ...$operations);
        $record = Role::query()->withoutGlobalScopes()->findOrFail($deleted->getKey());

        return [RoleResource::canEdit($record), RoleResource::canView($record), RoleResource::canEdit($live), RoleResource::canView($live)];
    };

    expect($answers('restore'))->toBe([true, true, false, false])
        ->and($answers('forceDelete'))->toBe([true, true, false, false])
        ->and($answers('select', 'insert', 'update', 'delete'))->toBe([false, false, true, true]);
});

/**
 * Puts the lock columns on the row, as somebody else's request would have.
 */
function lockRow(Model $record, ?User $owner, ?DateTimeInterface $until): void
{
    DB::table($record->getTable())->where('id', $record->getKey())->update(['locked_at' => now(), 'locked_user_id' => $owner?->getKey(), 'locked_until' => $until]);
}

/**
 * @return array{locked_at: ?string, locked_user_id: ?int, locked_until: ?string}
 */
function lockOf(Model $record): array
{
    return (array) DB::table($record->getTable())->where('id', $record->getKey())->first(['locked_at', 'locked_user_id', 'locked_until']);
}

it('does not open the page of a deleted record to who may neither restore nor delete for good that record', function (): void {
    Gate::policy(Role::class, RecordRefusingPolicy::class);
    $refused = binned(Role::factory()->create());
    $for_good_only = binned(Role::factory()->create(['name' => RecordRefusingPolicy::FOR_GOOD_ONLY]));
    BackofficeBrowser::signIn($refused, 'select', 'update', 'restore', 'forceDelete');
    $access = static function (Role $role): array {
        $record = Role::query()->withoutGlobalScopes()->findOrFail($role->getKey());

        return [RoleResource::canEdit($record), RoleResource::canView($record)];
    };

    expect($access($refused))->toBe([false, false])
        ->and($access($for_good_only))->toBe([true, true]);

    BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $refused->getKey()], panel: 'admin'))->assertNotFound();
    BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $for_good_only->getKey()], panel: 'admin'))->assertOk();
});

it('leaves the save button of a live record as its page wants it', function (): void {
    $role = Role::factory()->create();
    BackofficeBrowser::signIn($role, 'select', 'update');

    Livewire::test(EditRoleWithHiddenSave::class, ['record' => $role->getKey()])
        ->assertSuccessful()
        ->assertActionDoesNotExist(TestAction::make('save')->schemaComponent('form-actions', schema: 'content'));
});

it('fills the form again and takes the lease when somebody else restored the record meanwhile, through the panel', function (string $method): void {
    $role = binned(Role::factory()->create());
    $user = BackofficeBrowser::signIn($role, 'select', 'update', 'restore');
    $opened = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin'))->assertOk();

    DB::table($role->getTable())->where('id', $role->getKey())->update(['deleted_at' => null, 'name' => 'renamed_by_somebody_else']);
    $next = BackofficeBrowser::call(BackofficeBrowser::snapshot($opened), $method, ['data.description' => 'mine'])->assertOk();

    expect(json_decode(BackofficeBrowser::snapshot($next), true)['data']['data'][0]['name'])->toBe('renamed_by_somebody_else')
        ->and(lockOf($role)['locked_user_id'])->toBe($user->getKey());

    BackofficeBrowser::call(BackofficeBrowser::snapshot($next), 'save')->assertOk();

    expect(DB::table($role->getTable())->where('id', $role->getKey())->value('name'))->toBe('renamed_by_somebody_else')
        ->and(DB::table($role->getTable())->where('id', $role->getKey())->value('description'))->toBe('mine');
})->with(['any call' => 'refresh', 'a save at once' => 'save']);

it('asks before anything else when who restored the record meanwhile is working on it', function (): void {
    $role = binned(Role::factory()->create());
    BackofficeBrowser::signIn($role, 'select', 'update', 'restore');
    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()]);

    DB::table($role->getTable())->where('id', $role->getKey())->update(['deleted_at' => null]);
    lockRow($role, colleague(), now()->addMinutes(10));

    $page->call('refresh')
        ->assertSet('record_is_read_only', true)
        ->assertActionMounted('recordHeldWarning');
});

it('lets a colleague restore a record right after it was deleted from its page, through the panel', function (): void {
    $role = Role::factory()->create();
    $address = static fn (): string => RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin');
    BackofficeBrowser::signIn($role, 'select', 'update', 'delete');
    $opened = BackofficeBrowser::open($address())->assertOk();

    expect(lockOf($role)['locked_user_id'])->not->toBeNull();
    BackofficeBrowser::press(BackofficeBrowser::snapshot($opened), 'delete')->assertOk();

    expect(isInTheBin($role))->toBeTrue()
        ->and(array_filter(lockOf($role)))->toBe([]);

    test()->flushSession();
    BackofficeBrowser::signIn($role, 'select', 'restore');
    BackofficeBrowser::press(BackofficeBrowser::snapshot(BackofficeBrowser::open($address())->assertOk()), 'restore')->assertOk();

    expect(isInTheBin($role))->toBeFalse();
});

it('leaves on a record deleted from its page the lock its author put there on purpose', function (?DateTimeInterface $until): void {
    $role = Role::factory()->create();
    lockRow($role, BackofficeBrowser::signIn($role, 'select', 'update', 'delete'), $until);
    $lock = lockOf($role);

    Livewire::test(EditRole::class, ['record' => $role->getKey()])->assertSet('record_is_read_only', false)->callAction('delete');

    expect(isInTheBin($role))->toBeTrue()
        ->and(lockOf($role))->toBe($lock);
})->with([
    'without a deadline' => [null],
    'until tomorrow' => [fn (): DateTimeInterface => now()->addDay()],
]);

it('says who holds a deleted record when its lock refuses the restore or the delete for good', function (string $action, bool $frozen): void {
    $role = binned(Role::factory()->create());
    $holder = User::factory()->create(['name' => 'Ada Holder']);
    BackofficeBrowser::signIn($role, 'select', 'update', 'restore', 'forceDelete');
    lockRow($role, $frozen ? null : $holder, $frozen ? null : now()->addHour());
    $before = (array) DB::table($role->getTable())->where('id', $role->getKey())->first();

    $refusal = Notification::make()
        ->danger()
        ->persistent()
        ->title(__('app.locking.held.heading'))
        ->body($frozen ? __('app.locking.held.frozen') : __('app.locking.held.by_until', ['user' => 'Ada Holder', 'until' => $before['locked_until']]));

    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->callAction($action)
        ->assertSuccessful()
        ->assertNotified($refusal)
        ->assertActionNotMounted($action)
        ->assertActionVisible('restore');

    expect($page->instance()->getSchema('form')->isDisabled())->toBeTrue()
        ->and((array) DB::table($role->getTable())->where('id', $role->getKey())->first())->toBe($before);

    // The row action of the list meets the same lock.
    Livewire::test(ListRoles::class)
        ->loadTable()
        ->filterTable('deleted_at', 'only')
        ->callAction(TestAction::make($action)->table($role))
        ->assertSuccessful()
        ->assertNotified($refusal);

    expect((array) DB::table($role->getTable())->where('id', $role->getKey())->first())->toBe($before);
})->with(['restore', 'forceDelete'])->with(['held by a person' => false, 'frozen' => true]);

it('answers a restore refused by a lock with the page and not with an error, through the panel', function (): void {
    $role = binned(Role::factory()->create());
    BackofficeBrowser::signIn($role, 'select', 'restore');
    lockRow($role, colleague(), now()->addHour());

    $opened = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin'))->assertOk();
    BackofficeBrowser::press(BackofficeBrowser::snapshot($opened), 'restore')->assertOk();

    expect(isInTheBin($role))->toBeTrue();
});

/**
 * A role with a permission and a holder, or a user with a role and a permission of their own.
 */
function withRelations(Role|User $record): Role|User
{
    $permission = Permission::findOrCreate('default.core_fields.select', 'web');
    $record->givePermissionTo($permission);

    if ($record instanceof Role) {
        User::factory()->create()->assignRole($record);
    } else {
        $record->assignRole(Role::factory()->create(['guard_name' => 'web']));
    }

    return $record;
}

/**
 * @return array{permissions: int, roles: int}
 */
function relationsOf(Role|User $record): array
{
    $of_model = static fn (string $table): int => DB::table((string) config('permission.table_names.' . $table))->where('model_id', $record->getKey())->count();

    return $record instanceof Role
        ? ['permissions' => permissionsWrittenFor($record), 'roles' => DB::table((string) config('permission.table_names.model_has_roles'))->where('role_id', $record->getKey())->count()]
        : ['permissions' => $of_model('model_has_permissions'), 'roles' => $of_model('model_has_roles')];
}

dataset('records with relations', [
    'a role' => [fn (): Role => withRelations(Role::factory()->create()), EditRole::class, ListRoles::class],
    'a user' => [fn (): User => withRelations(User::factory()->create()), EditUser::class, ListUsers::class],
]);

it('takes nothing from a held record it refuses to restore or delete', function (Role|User $record, string $page, string $list, string $action, bool $deleted): void {
    // The permission of the role is one they hold, or the role would not be theirs to delete.
    BackofficeBrowser::grant(BackofficeBrowser::signIn($record, 'select', 'update', 'delete', 'restore', 'forceDelete'), 'default.core_fields.select');
    lockRow($record, colleague(), now()->addHour());

    if ($deleted) {
        binned($record);
    }

    $row = (array) DB::table($record->getTable())->where('id', $record->getKey())->first();
    $relations = ['permissions' => 1, 'roles' => 1];
    $untouched = static fn (): bool => $row === (array) DB::table($record->getTable())->where('id', $record->getKey())->first() && $relations === relationsOf($record);
    $open_list = static function () use ($list, $deleted): Testable {
        $component = Livewire::test($list)->loadTable();

        return $deleted ? $component->filterTable('deleted_at', 'only') : $component;
    };

    expect($untouched())->toBeTrue();

    // A live record has no delete for good on its page.
    if ($deleted || $action === 'delete') {
        // The page of a live record that is held opens with a question: read-only is the answer.
        Livewire::test($page, ['record' => $record->getKey()])
            ->call('unmountAction')
            ->callAction($action)
            ->assertNotified(__('app.locking.held.heading'));
        expect($untouched())->toBeTrue();
    }

    $open_list()->callAction(TestAction::make($action)->table($record))->assertNotified(__('app.locking.held.heading'));
    expect($untouched())->toBeTrue();

    $open_list()->selectTableRecords([$record->getKey()])
        ->callAction(TestAction::make($action)->table()->bulk())
        ->assertNotified(__('app.messages.bulkOutcomeNone'));
    expect($untouched())->toBeTrue();
})->with('records with relations')->with([
    'restore' => ['restore', true],
    'delete for good' => ['forceDelete', true],
    'delete' => ['delete', false],
    'delete for good of a live record' => ['forceDelete', false],
]);

it('takes nothing from a held role it refuses to delete for good, through the panel', function (): void {
    $role = binned(withRelations(Role::factory()->create()));
    BackofficeBrowser::grant(BackofficeBrowser::signIn($role, 'select', 'forceDelete'), 'default.core_fields.select');
    lockRow($role, colleague(), now()->addHour());

    $opened = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role->getKey()], panel: 'admin'))->assertOk();
    BackofficeBrowser::press(BackofficeBrowser::snapshot($opened), 'forceDelete')->assertOk();

    expect(isInTheBin($role))->toBeTrue()
        ->and(relationsOf($role))->toBe(['permissions' => 1, 'roles' => 1]);
});

it('does not say who holds a record to who may no longer delete it for good', function (): void {
    $role = binned(Role::factory()->create());
    $user = BackofficeBrowser::signIn($role, 'select', 'restore', 'forceDelete');
    lockRow($role, colleague(), now()->addHour());
    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()])->mountAction('forceDelete')->assertActionMounted('forceDelete');

    // The permission goes while the confirmation is open.
    Unattended::run(static fn () => $user->roles()->where('name', 'like', 'operator_%')->sole()->revokePermissionTo(PermissionName::forModel($role, 'forceDelete')));
    $user->unsetRelations();
    Once::flush();

    $page->callMountedAction()->assertNotNotified();

    expect(isInTheBin($role))->toBeTrue();
});

it('reports a lock met once the operation has started, and says it in the page', function (): void {
    Exceptions::fake();
    $role = binned(Role::factory()->create());
    BackofficeBrowser::signIn($role, 'select', 'restore');
    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()]);
    Role::restoring(static fn (): never => throw new LockedModelException('The lock of another record'));

    $page->callAction('restore')->assertSuccessful()->assertNotified(__('app.locking.held.heading'));

    Exceptions::assertReported(LockedModelException::class);
    expect(isInTheBin($role))->toBeTrue();
});

it('edits a record that was held when its page was opened, once it is freed and restored from there', function (): void {
    $role = Role::factory()->create();
    BackofficeBrowser::signIn($role, 'select', 'update', 'restore');
    lockRow($role, colleague(), now()->addHour());
    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()])->assertSet('record_is_read_only', true);
    $page->call('unmountAction');

    DB::table($role->getTable())->where('id', $role->getKey())->update(['deleted_at' => now(), 'locked_at' => null, 'locked_user_id' => null, 'locked_until' => null]);
    $page->call('refresh')->callAction('restore')->assertSet('record_is_read_only', false);

    $page->fillForm(['description' => 'edited_after_all'])->call('save')->assertHasNoFormErrors();

    expect(DB::table($role->getTable())->where('id', $role->getKey())->value('description'))->toBe('edited_after_all');
});

it('opens deleted records, read-only, on every resource of Core with a bin and a page per record', function (): void {
    $missing = [];

    foreach (File::allFiles(dirname(__DIR__, 3) . '/app/Filament/Resources') as $file) {
        if (! str_ends_with($file->getFilename(), 'Resource.php')) {
            continue;
        }

        $resource = 'Laraplate\\Core\\Filament\\Resources\\' . str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        $model = new ReflectionClass($resource::getModel())->newInstanceWithoutConstructor();
        $has_bin = $model instanceof ISoftDeletableModel && (! method_exists($model, 'softDeletesEnabledInCode') || $model->softDeletesEnabledInCode() !== false);
        $has_record_page = collect($resource::getPages())->contains(static fn (PageRegistration $page): bool => is_a($page->getPage(), EditRecord::class, true) || is_a($page->getPage(), ViewRecord::class, true));

        if (! $has_bin || ! $has_record_page) {
            continue;
        }

        array_push($missing, ...DeletedRecordPagesAudit::missingOn($resource));
    }

    expect($missing)->toBe([]);
});
