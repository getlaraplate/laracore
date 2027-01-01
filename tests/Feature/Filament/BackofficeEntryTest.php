<?php

declare(strict_types=1);

use App\Models\User as AppUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who enters the backoffice: the superadmin, and who holds its permission on `web`.
 */
function visitor(?Role $role = null, array $attributes = []): AppUser
{
    $user = AppUser::query()->create([...User::factory()->raw(), 'email_verified_at' => now(), ...$attributes]);

    if ($role instanceof Role) {
        $user->assignRole($role);
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return AppUser::query()->findOrFail($user->getKey());
}

function roleOfTheEntry(string $guard = 'web'): Role
{
    return Role::findOrCreate('entry', $guard)->givePermissionTo(Permission::findOrCreate(BackofficeBrowser::ENTRY, $guard));
}

function enters(AppUser $user): bool
{
    return $user->canAccessPanel(Filament::getPanel('admin'));
}

it('creates the permission of the backoffice at every refresh of the permissions', function (): void {
    $this->artisan('permission:refresh', ['--quiet' => true]);
    $this->artisan('permission:refresh', ['--quiet' => true]);

    expect(Permission::query()->where('name', BackofficeBrowser::ENTRY)->where('guard_name', 'web')->count())->toBe(1);
});

it('gives the permission to the admin role of a new installation', function (): void {
    $this->artisan('permission:refresh', ['--quiet' => true]);
    Artisan::call('db:seed', ['--class' => CoreDatabaseSeeder::class, '--no-interaction' => true]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $enters = AppUser::query()->withoutGlobalScopes()->get()->mapWithKeys(static fn (AppUser $user): array => [$user->username => enters($user)])->all();

    expect($enters)->toEqual([
        (string) config('permission.users.superadmin') => true,
        (string) config('permission.users.admin') => true,
        (string) config('permission.users.guest') => false,
        (string) config('permission.users.system') => false,
    ]);
});

it('lets in who holds the permission of the backoffice', function (Closure $user, bool $enters): void {
    expect(enters($user()))->toBe($enters);
})->with([
    'nobody in particular' => [fn (): AppUser => visitor(), false],
    'by a role' => [fn (): AppUser => visitor(roleOfTheEntry()), true],
    'by the role above theirs' => [function (): AppUser {
        $child = Role::findOrCreate('below', 'web');
        $child->forceFill(['parent_id' => roleOfTheEntry()->getKey()])->save();

        return visitor($child->fresh());
    }, true],
    'on another guard' => [fn (): AppUser => visitor(roleOfTheEntry('api')), false],
    'the superadmin' => [fn (): AppUser => visitor(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')), true],
    'a service account' => [fn (): AppUser => visitor(roleOfTheEntry(), ['is_service_account' => true]), false],
    'the anonymous account' => [fn (): AppUser => visitor(roleOfTheEntry(), ['name' => config('permission.users.guest'), 'username' => config('permission.users.guest')]), false],
    'a token' => [function (): AppUser {
        $user = visitor(roleOfTheEntry());

        return $user->withAccessToken($user->createToken('t', [BackofficeBrowser::ENTRY])->accessToken);
    }, false],
]);

it('takes no other permission for the entry', function (string $guard): void {
    DB::table((new Permission)->getTable())->insert(['name' => 'default.users.other', 'guard_name' => $guard, 'created_at' => now(), 'updated_at' => now()]);
    $role = Role::findOrCreate('other', $guard)->givePermissionTo(Permission::query()->where('name', 'default.users.other')->sole());
    $user = visitor($role);
    DB::table((new Permission)->getTable())->where('name', 'default.users.other')->update(['name' => '*']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(enters($user))->toBeFalse();
})->with(['admin', 'web'])->skip(fn (): bool => DB::getDriverName() !== 'sqlite', 'The database refuses the name.');

it('opens a page to who enters and may read it', function (): void {
    BackofficeBrowser::signIn(new Role(), 'select');

    BackofficeBrowser::open(RoleResource::getUrl())->assertOk();
});

it('asks for the records the permissions of `web` in the backoffice, and those of the request everywhere else', function (): void {
    expect(AuthorizationService::guardOfRecords())->toBe('web');

    auth()->shouldUse('admin');
    expect(AuthorizationService::guardOfRecords())->toBe('web');

    auth()->shouldUse('api');
    expect(AuthorizationService::guardOfRecords())->toBe('api');

    config(['laraplate.panel.guard' => 'staff']);
    auth()->shouldUse('web');
    expect(AuthorizationService::guardOfRecords())->toBe('web');
});
