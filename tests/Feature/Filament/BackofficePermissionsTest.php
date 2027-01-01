<?php

declare(strict_types=1);

use function Filament\get_authorization_response;

use App\Models\User as AppUser;
use Filament\Facades\Filament;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Once;
use Laraplate\Core\Filament\Resources\Fields\FieldResource;
use Laraplate\Core\Filament\Resources\Licenses\LicenseResource;
use Laraplate\Core\Filament\Resources\Modifications\ModificationResource;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Resources\Settings\Tables\SettingsTable;
use Laraplate\Core\Filament\Resources\Tags\TagResource;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Filament\OrderedListing;
use Laraplate\Core\Tests\Stubs\Filament\RecordRefusingPolicy;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Unattended;

/**
 * Every page of the backoffice asks for the permission of the record: through the address of the page and the endpoint
 * of Livewire, for a user signed in on the guard of the panel whose permissions are on `web`, as in an installation.
 */

/**
 * Filament's abilities, each with the operation it asks. A model without a bin has no permission to delete or restore:
 * its delete is for good, its restore is for nobody.
 *
 * @return array<string, string|null>
 */
function abilitiesOf(string $model): array
{
    $has_bin = DB::table((new Permission)->getTable())->where('guard_name', 'web')->where('name', PermissionName::forClass($model, 'delete'))->exists();
    $delete = $has_bin ? 'delete' : 'forceDelete';
    $restore = $has_bin ? 'restore' : null;

    return [
        'viewAny' => 'select', 'view' => 'select',
        'create' => 'insert', 'replicate' => 'insert',
        'update' => 'update', 'reorder' => 'update',
        'delete' => $delete, 'deleteAny' => $delete,
        'restore' => $restore, 'restoreAny' => $restore,
        'forceDelete' => 'forceDelete', 'forceDeleteAny' => 'forceDelete',
    ];
}

/**
 * The resources whose model has permissions, whatever module they come from.
 *
 * @return list<class-string<resource>>
 */
function governedResources(): array
{
    return array_values(array_filter(
        Filament::getPanel('admin')->getResources(),
        static fn (string $resource): bool => ! in_array($resource::getModel(), [License::class, Modification::class], true),
    ));
}

function policyAnswers(string $model, string $ability): bool
{
    $policy = Gate::getPolicyFor($model);

    return $policy !== null && method_exists($policy, $ability);
}

function tagRow(string $name = 'Before'): Tag
{
    $tag = Tag::query()->create(['type' => 'topic']);
    $tag->setTranslation('en', ['name' => $name, 'slug' => str($name)->slug()->value()]);

    return $tag;
}

function roleNameInTheDatabase(Role $role): ?string
{
    return DB::table($role->getTable())->where('id', $role->getKey())->value('name');
}

it('opens no list and no create page to who holds only the entry to the panel', function (): void {
    $this->artisan('permission:refresh', ['--quiet' => true]);
    config(['core.auth.licenses.enabled' => true]);
    BackofficeBrowser::signIn(new Role());

    $answers = [];

    foreach (Filament::getPanel('admin')->getResources() as $resource) {
        foreach (['index', 'create'] as $page) {
            if ($resource::hasPage($page) && ! policyAnswers($resource::getModel(), 'viewAny')) {
                $answers[$resource . ' ' . $page] = BackofficeBrowser::open($resource::getUrl($page))->getStatusCode();
            }
        }
    }

    expect($answers)->not->toBeEmpty()
        ->and(array_filter($answers, static fn (int $status): bool => $status !== 403))->toBe([]);
});

it('gives every resource of every module the abilities of the permission held, and no other', function (): void {
    $this->artisan('permission:refresh', ['--quiet' => true]);
    $user = BackofficeBrowser::signIn(new Role());
    $names = DB::table((new Permission)->getTable())->where('guard_name', 'web')->pluck('name');
    $wrong = [];

    foreach ([null, 'select', 'insert', 'update', 'delete', 'restore', 'forceDelete'] as $held) {
        Unattended::run(static function () use ($held, $names, $user): void {
            $role = Role::findOrCreate('holds_' . ($held ?? 'nothing'), 'web');
            $role->givePermissionTo($held === null ? [] : $names->filter(static fn (string $name): bool => str_ends_with($name, '.' . $held))->all());
            $user->syncRoles(Role::findByName('backoffice', 'web'), $role);
        });
        Auth::guard('admin')->setUser(AppUser::query()->findOrFail($user->getKey()));
        Once::flush();

        foreach (governedResources() as $resource) {
            $model = $resource::getModel();

            foreach (abilitiesOf($model) as $ability => $operation) {
                if (policyAnswers($model, $ability)) {
                    continue;
                }

                // The commands of the scheduler are the superadmin's, whatever one holds on their table.
                $expected = $held !== null && $operation === $held && ($model !== CronJob::class || $held === 'select');

                if ($expected !== get_authorization_response($ability, $model)->allowed()) {
                    $wrong[] = sprintf('%s %s with %s', $resource, $ability, $held ?? 'nothing');
                }
            }
        }
    }

    expect(governedResources())->not->toBeEmpty()
        ->and($wrong)->toBe([]);
});

it('knows a permission for the model of every resource, but the two that have none by design', function (): void {
    $this->artisan('permission:refresh', ['--quiet' => true]);
    $names = DB::table((new Permission)->getTable())->where('guard_name', 'web')->pluck('name')->flip();

    $without = array_filter(
        Filament::getPanel('admin')->getResources(),
        static fn (string $resource): bool => ! $names->has(PermissionName::forClass($resource::getModel(), 'select')),
    );

    expect(array_values($without))->toEqualCanonicalizing([LicenseResource::class, ModificationResource::class]);
});

it('opens the list to who may read it, and leaves the others out of the navigation', function (): void {
    BackofficeBrowser::signIn(new Role(), 'select');

    BackofficeBrowser::open(RoleResource::getUrl())->assertOk()
        ->assertSee(RoleResource::getUrl(), false)
        ->assertDontSee(FieldResource::getUrl(), false);
    BackofficeBrowser::open(FieldResource::getUrl())->assertForbidden();
});

it('refuses a call of the open list once the permission is taken away', function (): void {
    $user = BackofficeBrowser::signIn(new Role());
    $extra = BackofficeBrowser::grant($user, PermissionName::forModel(new Role(), 'select'));
    $list = BackofficeBrowser::open(RoleResource::getUrl())->assertOk();

    Unattended::run(static fn () => $extra->syncPermissions([]));

    BackofficeBrowser::call(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'loadTable')->assertForbidden();
});

it('opens the create page to who may insert', function (array $operations, int $status): void {
    BackofficeBrowser::signIn(new Role(), ...$operations);

    BackofficeBrowser::open(RoleResource::getUrl('create'))->assertStatus($status);
})->with([
    'select and insert' => [['select', 'insert'], 200],
    'everything but insert' => [['select', 'update', 'delete', 'restore', 'forceDelete'], 403],
]);

it('opens the edit page to who may update', function (array $operations, int $status): void {
    $role = Role::factory()->create(['name' => 'edited', 'guard_name' => 'web']);
    BackofficeBrowser::signIn($role, ...$operations);

    BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertStatus($status);
})->with([
    'select and update' => [['select', 'update'], 200],
    'everything but update' => [['select', 'insert', 'delete', 'restore', 'forceDelete'], 403],
]);

it('saves for who may update', function (): void {
    $role = Role::factory()->create(['name' => 'edited', 'guard_name' => 'web']);
    BackofficeBrowser::signIn($role, 'select', 'update');

    $page = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();
    BackofficeBrowser::call(BackofficeBrowser::snapshot($page), 'save', ['data.description' => 'told'])->assertOk();

    expect(DB::table($role->getTable())->where('id', $role->getKey())->value('description'))->toBe('told');
});

it('refuses a call of the open edit page once the permission is taken away', function (string $method, array $parameters): void {
    $role = Role::factory()->create(['name' => 'edited', 'guard_name' => 'web']);
    $user = BackofficeBrowser::signIn($role, 'select');
    $extra = BackofficeBrowser::grant($user, PermissionName::forModel($role, 'update'), PermissionName::forModel($role, 'delete'));
    $page = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();

    Unattended::run(static fn () => $extra->syncPermissions([]));

    BackofficeBrowser::call(BackofficeBrowser::snapshot($page), $method, ['data.name' => 'renamed'], ...$parameters)->assertForbidden();

    expect(roleNameInTheDatabase($role))->toBe('edited');
})->with([
    'save' => ['save', []],
    'an action' => ['mountAction', ['delete']],
]);

it('refuses a creation called on the open page once the permission is taken away', function (): void {
    $user = BackofficeBrowser::signIn(new Role(), 'select');
    $extra = BackofficeBrowser::grant($user, PermissionName::forModel(new Role(), 'insert'));
    $page = BackofficeBrowser::open(RoleResource::getUrl('create'))->assertOk();

    Unattended::run(static fn () => $extra->syncPermissions([]));

    BackofficeBrowser::call(BackofficeBrowser::snapshot($page, '"savedDataHash"'), 'create', ['data.name' => 'made', 'data.guard_name' => 'web'])->assertForbidden();

    expect(Role::query()->where('name', 'made')->exists())->toBeFalse();
});

it('does not delete from the edit page without the permission', function (array $operations, bool $deleted): void {
    $role = Role::factory()->create(['name' => 'edited', 'guard_name' => 'web']);
    BackofficeBrowser::signIn($role, 'select', 'update', ...$operations);
    $page = BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();

    BackofficeBrowser::press(BackofficeBrowser::snapshot($page), 'delete');

    expect(DB::table($role->getTable())->where('id', $role->getKey())->whereNotNull('deleted_at')->exists())->toBe($deleted);
})->with([
    'without delete' => [['restore'], false],
    'with delete' => [['delete'], true],
]);

it('writes from the list only with the permission of the button', function (string $action, array $operations, bool $written): void {
    $role = Role::factory()->create(['name' => 'edited', 'guard_name' => 'web']);
    BackofficeBrowser::signIn($role, 'select', ...$operations);
    $list = BackofficeBrowser::open(RoleResource::getUrl())->assertOk();

    BackofficeBrowser::pressOnRow(BackofficeBrowser::snapshot($list, '"isTableReordering"'), $action, $role->getKey(), $action === 'edit' ? ['description' => 'told'] : []);

    $row = DB::table($role->getTable())->where('id', $role->getKey())->first();
    expect($row === null || $row->description === 'told' || $row->deleted_at !== null)->toBe($written);
})->with([
    'edit without update' => ['edit', ['delete'], false],
    'edit' => ['edit', ['update'], true],
    'delete without delete' => ['delete', ['update'], false],
    'delete' => ['delete', ['delete'], true],
    'delete for good without forceDelete' => ['forceDelete', ['delete'], false],
    'delete for good' => ['forceDelete', ['forceDelete'], true],
]);

it('finds in the global search only what the user may read', function (): void {
    $role = Role::factory()->create(['name' => 'findable_role', 'guard_name' => 'web']);
    BackofficeBrowser::signIn(new Field(), 'select');

    expect(RoleResource::canAccess())->toBeFalse()
        ->and(RoleResource::canGloballySearch())->toBeFalse();

    BackofficeBrowser::signIn($role, 'select');

    expect(RoleResource::canAccess())->toBeTrue();
});

it('opens every page of a resource to the superadmin', function (): void {
    config(['core.auth.licenses.enabled' => true]);
    $user = BackofficeBrowser::signIn(new Role());
    $role = Unattended::run(static function () use ($user): Role {
        $user->syncRoles(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web'));

        return Role::factory()->create(['guard_name' => 'web']);
    });

    BackofficeBrowser::open(RoleResource::getUrl())->assertOk();
    BackofficeBrowser::open(RoleResource::getUrl('create'))->assertOk();
    BackofficeBrowser::open(RoleResource::getUrl('edit', ['record' => $role]))->assertOk();
    BackofficeBrowser::open(LicenseResource::getUrl())->assertOk();
    BackofficeBrowser::open(ModificationResource::getUrl())->assertOk();
});

it('does not enter the panel with the permissions of the tables alone', function (): void {
    $user = BackofficeBrowser::signIn(new Role(), 'select');
    Unattended::run(static fn () => $user->removeRole(Role::findByName('backoffice', 'web')));

    BackofficeBrowser::open(RoleResource::getUrl())->assertForbidden();
});

it('keeps the licenses to the superadmin, since they have no permission', function (): void {
    $this->artisan('permission:refresh', ['--quiet' => true]);
    config(['core.auth.licenses.enabled' => true]);
    $user = BackofficeBrowser::signIn(new Role());
    Unattended::run(static fn () => $user->assignRole(Role::findOrCreate('everything', 'web')->givePermissionTo(Permission::query()->where('guard_name', 'web')->get())));

    BackofficeBrowser::open(LicenseResource::getUrl())->assertForbidden();
    BackofficeBrowser::open(LicenseResource::getUrl('create'))->assertForbidden();
});

it('leaves a model with a policy to its policy', function (): void {
    $role = Role::factory()->create(['guard_name' => 'web']);
    BackofficeBrowser::signIn($role, 'select', 'update', 'restore', 'forceDelete');
    Gate::policy(Role::class, RecordRefusingPolicy::class);

    expect(get_authorization_response('update', $role)->allowed())->toBeFalse()
        ->and(get_authorization_response('restoreAny', Role::class)->allowed())->toBeTrue()
        // The policy has nothing to say on these: the permission answers.
        ->and(get_authorization_response('viewAny', Role::class)->allowed())->toBeTrue()
        ->and(get_authorization_response('create', Role::class)->allowed())->toBeFalse();
});

it('keeps to the superadmin a model without permissions of its own, and says nothing on another ability', function (): void {
    $user = BackofficeBrowser::signIn(new Role());

    expect(get_authorization_response('update', OrderedListing::class)->allowed())->toBeFalse()
        ->and(get_authorization_response('update', stdClass::class)->allowed())->toBeTrue()
        ->and(get_authorization_response('publish', Role::class)->allowed())->toBeTrue();

    Unattended::run(static fn () => $user->syncRoles(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));

    expect(get_authorization_response('update', OrderedListing::class)->allowed())->toBeTrue();
});

it('answers inside the panel only', function (string $ability): void {
    $user = BackofficeBrowser::signIn(new Role(), 'select');
    $user = AppUser::query()->findOrFail($user->getKey());
    Filament::setCurrentPanel(null);
    Once::flush();

    // No policy and no rule: the gate answers no to both, as it always did.
    expect(Gate::forUser($user)->allows($ability, Role::class))->toBeFalse()
        ->and($user->can($ability, Role::class))->toBeFalse()
        ->and($user->can(PermissionName::forModel(new Role(), 'select')))->toBeTrue()
        ->and($user->can(PermissionName::forModel(new Role(), 'update')))->toBeFalse();

    Gate::define('approve-things', static fn (User $user): bool => true);
    expect($user->can('approve-things'))->toBeTrue();
})->with(['viewAny', 'update']);

it('asks each permission once for a list of 25 rows', function (): void {
    $user = BackofficeBrowser::signIn(new Tag(), 'select', 'insert', 'update', 'delete', 'restore', 'forceDelete');

    foreach (range(1, 25) as $number) {
        tagRow('Tag ' . $number);
    }

    $asked = static function (int $rows): array {
        Tag::query()->orderBy('id')->skip($rows)->take(100)->get()->each(static fn (Tag $tag) => DB::table($tag->getTable())->where('id', $tag->getKey())->delete());
        $list = BackofficeBrowser::open(TagResource::getUrl())->assertOk();
        $snapshot = BackofficeBrowser::snapshot($list, '"isTableReordering"');
        $permissions = [];
        $queries = [];
        // After, not before: the answer of the permission package ends the callbacks that come first.
        Gate::after(static function (?User $user, string $ability) use (&$permissions): void {
            if (str_starts_with($ability, 'default.')) {
                $permissions[] = $ability;
            }
        });
        DB::listen(static function (object $query) use (&$queries): void {
            if (preg_match('/permissions|roles/', $query->sql) === 1) {
                $queries[] = $query->sql;
            }
        });
        BackofficeBrowser::call($snapshot, 'loadTable')->assertOk();

        return [count($permissions), count($queries)];
    };

    [$permissions_of_25, $queries_of_25] = $asked(25);
    [$permissions_of_1, $queries_of_1] = $asked(1);

    expect($queries_of_25)->toBe($queries_of_1)
        ->and($permissions_of_25)->toBe($permissions_of_1);
});

it('shows the pending requests to who may decide on them, and to their author', function (?string $permission, bool $author, int $status, bool $listed): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['type' => 'string', 'value' => 'original', 'choices' => null]);
    $user = BackofficeBrowser::signIn(new Role());

    if ($permission !== null) {
        BackofficeBrowser::grant($user, $permission);
    }

    $writer = $author ? $user : Unattended::run(static fn (): User => User::factory()->create());
    $request = Modification::query()->create([
        'modifiable_type' => Setting::class, 'modifiable_id' => $setting->getKey(),
        'modifier_id' => $writer->getKey(), 'modifier_type' => AppUser::class,
        'active' => true, 'operation' => 'update', 'approvers_required' => 1, 'disapprovers_required' => 1, 'md5' => md5('one'),
        'modifications' => ['value' => ['original' => 'original', 'modified' => 'changed_value']],
    ]);

    $list = BackofficeBrowser::open(ModificationResource::getUrl())->assertStatus($status);

    if ($status !== 200) {
        return;
    }

    $rows = BackofficeBrowser::call(BackofficeBrowser::snapshot($list, '"isTableReordering"'), 'loadTable')->assertOk();
    $row = '.table.records.' . $request->getKey();
    $listed ? $rows->assertSee($row, false) : $rows->assertDontSee($row, false);
})->with([
    'nobody in particular' => [null, false, 403, false],
    'who may approve the settings' => ['default.core_settings.approve', false, 200, true],
    'who may approve another entity' => ['default.cms_contents.approve', false, 200, false],
    'the author' => [null, true, 200, true],
]);

it('offers in the filters of the settings the groups and the modules of the rows one reads', function (bool $superadmin_first): void {
    foreach (['one_group' => 'Core', 'another_group' => 'CMS'] as $group => $module) {
        $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['group_name' => $group]);
        Setting::query()->whereKey($setting->getKey())->toBase()->update(['module' => $module]);
    }

    $options = static fn (string $method): array => array_keys(new ReflectionMethod(SettingsTable::class, $method)->invoke(null));
    $expect_of_the_superadmin = static function () use ($options): void {
        $user = BackofficeBrowser::signIn(new Setting);
        Unattended::run(static fn () => $user->syncRoles(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));
        expect($options('cachedGroupNameOptions'))->toContain('one_group', 'another_group')
            ->and($options('cachedModuleOptions'))->toContain('Core', 'CMS');
    };
    $expect_of_the_person = static function () use ($options): void {
        $user = BackofficeBrowser::signIn(new Setting, 'select');
        BackofficeBrowser::leaveOnly(BackofficeBrowser::grant($user, 'default.core_settings.select'), 'default.core_settings.select', 'group_name', 'one_group');
        expect($options('cachedGroupNameOptions'))->toBe(['one_group'])
            ->and($options('cachedModuleOptions'))->toBe(['Core']);
    };

    foreach ($superadmin_first ? [$expect_of_the_superadmin, $expect_of_the_person] : [$expect_of_the_person, $expect_of_the_superadmin] as $expect) {
        $expect();
    }
})->with(['the superadmin first' => [true], 'the superadmin after' => [false]]);

it('shows the rows an ACL leaves, in the list, in the pages of a record and in the global search', function (): void {
    $seen = tagRow('Seen here');
    $other = tagRow('Other here');
    DB::table($other->getTable())->where('id', $other->getKey())->update(['type' => 'another']);
    $user = BackofficeBrowser::signIn(new Tag, 'select', 'update');
    $role = BackofficeBrowser::grant($user, 'default.core_tags.select');
    BackofficeBrowser::leaveOnly($role, 'default.core_tags.select', 'type', 'topic');

    BackofficeBrowser::open(TagResource::getUrl('edit', ['record' => $seen]))->assertOk();
    BackofficeBrowser::open(TagResource::getUrl('edit', ['record' => $other]))->assertNotFound();
    $list = BackofficeBrowser::snapshot(BackofficeBrowser::open(TagResource::getUrl())->assertOk(), '"isTableReordering"');
    BackofficeBrowser::call($list, 'loadTable')->assertOk()->assertSee('Seen here')->assertDontSee('Other here');

    expect(TagResource::getGlobalSearchEloquentQuery()->pluck('id')->all())->toBe([$seen->getKey()]);

    Unattended::run(static fn () => $user->syncRoles(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));
    BackofficeBrowser::open(TagResource::getUrl('edit', ['record' => $other]))->assertOk();
});
