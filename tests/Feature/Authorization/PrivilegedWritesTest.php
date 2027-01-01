<?php

declare(strict_types=1);

use App\Models\User as AppUser;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Authorization\ActingAs;
use Laraplate\Core\Authorization\PermissionDecisionMemo;
use Laraplate\Core\Authorization\PrivilegeGuard;
use Laraplate\Core\Casts\FieldType;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Jobs\ProcessImportSessionJob;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Models\Passkey;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\ApiTokenService;
use Laraplate\Core\Support\CrudApiExposure;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\Import\ImportTestKit;
use Laraplate\Core\Tests\Support\Unattended;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\PermissionRegistrar;

/*
 * What a permission on the table is not enough for: the account of a superadmin, the names of the roles and of the
 * permissions, what one gives to oneself, the commands of the scheduler. The rules are of the models, so they are the
 * same for the CRUD, the API, an import and the backoffice, and ask nothing where nobody is signed in.
 */

const OPERATIONS_ON_A_TABLE = ['select', 'insert', 'update', 'delete', 'restore', 'forceDelete', 'lock', 'unlock'];

beforeEach(function (): void {
    Storage::fake('local');
    config(['queue.default' => 'database', 'core.auth.email_verification.enabled' => false]);
});

/**
 * Who holds every operation on the tables of these models, and these other permissions.
 *
 * @param  list<class-string<Illuminate\Database\Eloquent\Model>>  $models
 */
function holderOf(array $models, string ...$others): User
{
    $permissions = $others;

    foreach ($models as $model) {
        foreach (OPERATIONS_ON_A_TABLE as $operation) {
            $permissions[] = PermissionName::forClass($model, $operation);
        }
    }

    return ImportTestKit::person(...$permissions);
}

/**
 * Runs the code as a request of the person.
 */
function asPerson(User $person, Closure $code, string $guard = 'web'): mixed
{
    return ActingAs::run($person, $guard, $code);
}

function accountRow(User $user): stdClass
{
    return DB::table('users')->where('id', $user->getKey())->sole();
}

function roleWith(string $name, string ...$permissions): Role
{
    $role = Role::findOrCreate($name, 'web');

    foreach ($permissions as $permission) {
        $role->givePermissionTo(ImportTestKit::permission($permission));
    }

    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $role->fresh();
}

dataset('changes of an account', [
    'the e-mail' => [static fn (User $user) => $user->forceFill(['email' => 'changed@example.test'])->save()],
    'the password' => [static fn (User $user) => $user->forceFill(['password' => 'An0ther!Passw0rd'])->save()],
    'a column of the framework' => [static fn (User $user) => $user->forceFill(['two_factor_secret' => null, 'remember_token' => 'changed'])->save()],
    'the bin' => [static fn (User $user) => $user->delete()],
    'a deletion for good' => [static fn (User $user) => $user->forceDelete()],
    'a role taken' => [static fn (User $user) => $user->roles()->detach($user->roles()->pluck((new Role)->qualifyColumn('id'))->all())],
    'all roles taken' => [static fn (User $user) => $user->roles()->detach()],
    'a role taken from the side of the role' => [static fn (User $user) => $user->roles()->sole()->users()->detach($user)],
    'a token' => [static fn (User $user) => $user->createToken('t', ['default.users.select'])],
]);

it('leaves the account of a superadmin to the superadmins and to themselves', function (Closure $change, Closure $person, bool $allowed): void {
    $superadmin = ImportTestKit::superAdmin();
    $person = $person($superadmin);
    $before = [accountRow($superadmin), DB::table('vend_model_has_roles')->where('model_id', $superadmin->getKey())->count(), PersonalAccessToken::query()->count()];
    // The account as the Core reads it, whatever class the application signs it in with.
    $account = User::query()->findOrFail($superadmin->getKey());

    $write = static fn (): mixed => asPerson($person, static fn (): mixed => $change(AppUser::query()->findOrFail($account->getKey())));

    if ($allowed) {
        $write();

        expect([DB::table('users')->where('id', $superadmin->getKey())->first(), DB::table('vend_model_has_roles')->where('model_id', $superadmin->getKey())->count(), PersonalAccessToken::query()->count()])->not->toEqual($before);

        return;
    }

    expect($write)->toThrow(AuthorizationException::class)
        ->and([accountRow($superadmin), DB::table('vend_model_has_roles')->where('model_id', $superadmin->getKey())->count(), PersonalAccessToken::query()->count()])->toEqual($before);
})->with('changes of an account')->with([
    'who may write every user and every role' => [static fn (): User => holderOf([User::class, Role::class]), false],
    'another superadmin' => [static fn (): User => ImportTestKit::superAdmin(), true],
    'themselves' => [static fn (User $superadmin): User => $superadmin, true],
]);

it('leaves an account out of the bin to a superadmin when it is one of theirs', function (): void {
    $superadmin = ImportTestKit::superAdmin();
    $superadmin->delete();
    $person = holderOf([User::class]);
    $restore = static fn (): mixed => AppUser::query()->withTrashed()->findOrFail($superadmin->getKey())->restore();

    expect(static fn (): mixed => asPerson($person, $restore))->toThrow(AuthorizationException::class)
        ->and(accountRow($superadmin)->deleted_at)->not->toBeNull();

    asPerson(ImportTestKit::superAdmin(), $restore);
    expect(accountRow($superadmin)->deleted_at)->toBeNull();
});

it('knows a superadmin whatever class reads the account', function (): void {
    $superadmin = ImportTestKit::superAdmin();
    $account = User::query()->findOrFail($superadmin->getKey());

    expect(static fn (): mixed => asPerson(holderOf([User::class]), static fn (): bool => $account->forceFill(['email' => 'changed@example.test'])->save()))->toThrow(AuthorizationException::class);
});

it('changes an ordinary account with the permission of the table', function (): void {
    $user = ImportTestKit::person();

    asPerson(holderOf([User::class]), static fn (): bool => AppUser::query()->findOrFail($user->getKey())->forceFill(['email' => 'changed@example.test'])->save());

    expect(accountRow($user)->email)->toBe('changed@example.test');
});

/**
 * An account of the application whose one role holds these permissions, on one guard.
 */
function accountHolding(string $guard, string ...$permissions): AppUser
{
    return Unattended::run(static function () use ($guard, $permissions): AppUser {
        $role = Role::findOrCreate('held_' . uniqid(), $guard);

        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::findOrCreate($permission, $guard));
        }

        $user = AppUser::query()->create([...User::factory()->raw(), 'email_verified_at' => now()]);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    });
}

dataset('writes of an account beyond its preferences', [
    'the e-mail' => [static fn (User $user) => $user->forceFill(['email' => 'changed@example.test'])->save()],
    'the username' => [static fn (User $user) => $user->forceFill(['username' => 'changed'])->save()],
    'the password' => [static fn (User $user) => $user->forceFill(['password' => 'An0ther!Passw0rd'])->save()],
    'the name together with the e-mail' => [static fn (User $user) => $user->forceFill(['name' => 'Changed', 'email' => 'changed@example.test'])->save()],
    'the second factor' => [static fn (User $user) => $user->forceFill(['two_factor_secret' => 'changed'])->save()],
    'the kind of account' => [static fn (User $user) => $user->forceFill(['is_service_account' => true])->save()],
    'the validity' => [static fn (User $user) => $user->forceFill(['valid_to' => now()->subDay()])->save()],
    'the name of the anonymous account' => [static fn (User $user) => $user->forceFill(['name' => config('permission.users.guest')])->save()],
    'a lock' => [static fn (User $user) => $user->lock()],
    'a lock with a deadline' => [static fn (User $user) => $user->lock(null, now()->addHour())],
    'another deadline' => [static fn (User $user) => $user->setLockDeadline(now()->addHour())],
    'the bin' => [static fn (User $user) => $user->delete()],
    'a deletion for good' => [static fn (User $user) => $user->forceDelete()],
    'a token' => [static fn (User $user) => $user->createToken('t', ['default.users.select'])],
    'a passkey' => [static fn (User $user) => $user->passkeys()->create(['name' => 'key', 'credential_id' => 'id', 'credential' => []])],
]);

it('writes an account beyond its preferences for who holds all it holds', function (Closure $write, string $guard, array $held, bool $allowed): void {
    config(['permission.users.guest' => 'anonymous']);
    $account = accountHolding($guard, 'default.core_tags.select', 'default.core_tags.update');
    $person = holderOf([User::class], ...$held);
    $state = static fn (): array => [
        DB::table('users')->where('id', $account->getKey())->first(),
        DB::table('personal_access_tokens')->count(),
        DB::table('core_passkeys')->count(),
    ];
    $before = $state();
    $ask = static fn (): mixed => asPerson($person, static fn (): mixed => $write(AppUser::query()->findOrFail($account->getKey())));

    if (! $allowed) {
        expect($ask)->toThrow(AuthorizationException::class)
            ->and($state())->toEqual($before);

        return;
    }

    $ask();
    expect($state())->not->toEqual($before);
})->with('writes of an account beyond its preferences')->with([
    'who holds all of it' => ['web', ['default.core_tags.select', 'default.core_tags.update'], true],
    'who holds a part of it' => ['web', ['default.core_tags.select'], false],
    'who holds the same names on another guard' => ['api', ['default.core_tags.select', 'default.core_tags.update'], false],
]);

it('counts what an account holds by itself and through the roles above its own', function (Closure $give): void {
    $account = accountHolding('web');
    Unattended::run(static fn (): mixed => $give($account));
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    expect(static fn (): mixed => asPerson(holderOf([User::class]), static fn (): bool => AppUser::query()->findOrFail($account->getKey())->forceFill(['email' => 'changed@example.test'])->save()))
        ->toThrow(AuthorizationException::class);
})->with([
    'a permission of its own' => [static fn (AppUser $account) => $account->givePermissionTo(ImportTestKit::permission('default.core_tags.update'))],
    'the role above its own' => [static fn (AppUser $account) => $account->roles()->sole()->forceFill(['parent_id' => roleWith('above', 'default.core_tags.update')->getKey()])->save()],
]);

it('writes the preferences of any account with the permission of the table', function (Closure $account): void {
    $account = $account();

    asPerson(holderOf([User::class]), static fn (): bool => AppUser::query()->findOrFail($account->getKey())
        ->forceFill(['name' => 'Changed', 'lang' => 'it', 'timezone' => 'Europe/Rome', 'preferences' => ['theme' => 'dark']])->save());

    expect(accountRow($account)->name)->toBe('Changed')->and(accountRow($account)->timezone)->toBe('Europe/Rome');
})->with([
    'who holds more' => [static fn (): User => accountHolding('web', 'default.core_tags.update')],
    'a superadmin' => [static fn (): User => ImportTestKit::superAdmin()],
]);

it('writes one\'s own account without the comparison', function (): void {
    $account = accountHolding('api', 'default.core_tags.update');

    asPerson($account, static fn (): bool => AppUser::query()->findOrFail($account->getKey())->forceFill(['email' => 'changed@example.test'])->save());

    expect(accountRow($account)->email)->toBe('changed@example.test');
});

it('answers again once what somebody holds has changed', function (): void {
    $account = accountHolding('web', 'default.core_tags.update');
    $person = holderOf([User::class]);
    $may = static fn (): bool => resolve(PrivilegeGuard::class)->allows($account, 'lock');

    ImportTestKit::signIn($person);
    expect($may())->toBeFalse();
    Unattended::run(static fn () => $person->assignRole(roleWith('more', 'default.core_tags.update')));
    $person->unsetRelation('roles');
    expect($may())->toBeTrue();
    Unattended::run(static fn () => $account->givePermissionTo(ImportTestKit::permission('default.core_tags.delete')));
    expect($may())->toBeFalse();
});

it('sees at once the permissions a sync gives to a role or takes from it', function (): void {
    $account = accountHolding('web', 'default.core_tags.select');
    $person = holderOf([User::class], 'default.core_tags.select');
    $more = ImportTestKit::permission('default.core_tags.update')->getKey();
    $less = ImportTestKit::permission('default.core_tags.select')->getKey();
    $sync = static fn (array $keys): array => Unattended::run(static fn (): array => $account->roles()->sole()->permissions()->sync($keys));
    $may = static fn (): bool => resolve(PrivilegeGuard::class)->mayManage($account);

    ImportTestKit::signIn($person);
    expect($may())->toBeTrue();
    $sync([$less, $more]);
    expect($may())->toBeFalse();
    $sync([$less]);
    expect($may())->toBeTrue();
});

it('answers the same where the database returns integers as strings', function (): void {
    $within = accountHolding('web', 'default.core_tags.select');
    $beyond = accountHolding('web', 'default.core_tags.update');
    $person = holderOf([User::class], 'default.core_tags.select');
    $role = $within->roles()->sole();
    $answers = static function () use ($within, $beyond, $person, $role): array {
        app()->forgetScopedInstances();
        PermissionDecisionMemo::flush();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Once::flush();
        $guard = resolve(PrivilegeGuard::class);
        ImportTestKit::signIn(AppUser::query()->findOrFail($person->getKey()));
        $own = Role::query()->findOrFail($person->roles()->sole()->getKey());

        return [
            'within' => $guard->mayManage(AppUser::query()->findOrFail($within->getKey())),
            'beyond' => $guard->mayManage(AppUser::query()->findOrFail($beyond->getKey())),
            'oneself' => $guard->mayManage(AppUser::query()->findOrFail($person->getKey())),
            'a role' => $guard->mayChangePermissionsOf(Role::query()->findOrFail($role->getKey())),
            'their own role' => $guard->mayChangePermissionsOf($own),
            'roles in reach' => array_map(strval(...), $guard->rolesInReach() ?? []),
            'permissions in reach' => array_map(strval(...), $guard->permissionsInReach() ?? []),
        ];
    };
    $expected = $answers();
    $connection = DB::connection()->getPdo();
    $connection->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);

    try {
        $given = $answers();
    } finally {
        $connection->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    }

    expect($expected)->toMatchArray(['within' => true, 'beyond' => false, 'oneself' => true, 'a role' => true, 'their own role' => false])
        ->and($given)->toBe($expected);
});

it('locks and unlocks through the CRUD as the model does', function (string $verb, array $data, bool $many): void {
    $superadmin = ImportTestKit::superAdmin();
    $plain = ImportTestKit::person();

    foreach ($verb === 'unlock' ? [$superadmin, $plain] : [] as $account) {
        $account->lock();
    }

    $before = accountRow($superadmin);
    ImportTestKit::signIn(holderOf([User::class]));
    $ask = fn (array $which): TestResponse => $this->patchJson('/app/crud/' . $verb . '/core/users', [...$which, ...$data]);

    if ($many) {
        $ask(['id' => [$superadmin->getKey(), $plain->getKey()]])->assertOk();
    } else {
        $ask(['id' => $superadmin->getKey()])->assertForbidden();
        $ask(['id' => $plain->getKey()])->assertOk();
    }

    expect(accountRow($superadmin))->toEqual($before)
        ->and(accountRow($plain)->locked_at === null)->toBe($verb === 'unlock');
})->with([
    'a lock' => ['lock', []],
    'a lock with a deadline' => ['lock', ['locked_until' => '2100-01-01 00:00:00']],
    'a freeze' => ['lock', ['freeze' => true]],
    'an unlock' => ['unlock', []],
])->with(['one' => [false], 'many' => [true]]);

it('says that an account is locked to who changes or resets its password', function (Closure $ask): void {
    config(['core.locking.prevent_modifications' => true]);
    $superadmin = ImportTestKit::superAdmin();
    $superadmin->forceFill(['password' => 'Aa1!Current-Passw0rd'])->save();
    $superadmin->lock();
    $before = accountRow($superadmin);

    $ask->call($this, $superadmin)->assertStatus(423)->assertJsonPath('message', 'This model is locked');

    expect(accountRow($superadmin)->password)->toBe($before->password);
})->with([
    'the form of the password' => [function (User $superadmin): TestResponse {
        ImportTestKit::signIn(AppUser::query()->findOrFail($superadmin->getKey()));

        return $this->putJson(route('user-password.update'), ['current_password' => 'Aa1!Current-Passw0rd', 'password' => 'Bb2!Another-Passw0rd', 'password_confirmation' => 'Bb2!Another-Passw0rd']);
    }],
    'the link of the reset' => [function (User $superadmin): TestResponse {
        $token = Password::broker()->createToken($superadmin);
        ImportTestKit::forgetTheRequest();

        return $this->postJson(route('password.update'), ['token' => $token, 'email' => $superadmin->email, 'password' => 'Bb2!Another-Passw0rd', 'password_confirmation' => 'Bb2!Another-Passw0rd']);
    }],
]);

it('changes any account where nobody is signed in', function (Closure $change): void {
    $superadmin = ImportTestKit::superAdmin();

    $change(AppUser::query()->findOrFail($superadmin->getKey()));
})->with('changes of an account')->throwsNoExceptions();

/**
 * Signs the person in on `web`, or gives them the same operations on `api` and a token.
 *
 * @return array<string, string> The headers of their requests
 */
function signedInOn(string $surface, User $person, string $table): array
{
    if ($surface === 'web') {
        ImportTestKit::signIn($person);

        return [];
    }

    CrudApiExposure::enable();
    $names = array_map(static fn (string $operation): string => 'default.' . $table . '.' . $operation, OPERATIONS_ON_A_TABLE);
    $role = Role::findOrCreate('api_' . uniqid(), 'api');
    $role->givePermissionTo(Permission::query()->where('guard_name', 'api')->whereIn('name', $names)->get());
    $person->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $token = $person->createToken('t', $names)->plainTextToken;
    ImportTestKit::forgetTheRequest();

    return ['Authorization' => 'Bearer ' . $token];
}

it('answers the CRUD and the API as the model does', function (string $surface, string $verb, array $data): void {
    $superadmin = ImportTestKit::superAdmin();
    $user = ImportTestKit::person();
    $person = holderOf([User::class]);
    $headers = signedInOn($surface, $person, 'users');

    $path = $surface === 'api' ? '/api/v1/' : '/app/crud/';
    $ask = fn (User $account): int => $this->json($verb === 'update' ? 'PATCH' : 'DELETE', $path . $verb . '/core/users', ['id' => $account->getKey(), ...$data], $headers)->getStatusCode();
    $before = accountRow($superadmin);

    expect($ask($superadmin))->toBe(403)
        ->and(accountRow($superadmin))->toEqual($before)
        ->and($ask($user))->toBeLessThan(300)
        ->and(DB::table('users')->where(['id' => $user->getKey(), ...$data])->exists())->toBe($verb === 'update');
})->with(['web', 'api'])->with([
    'an update' => ['update', ['email' => 'changed@example.test']],
    'a deletion' => ['delete', []],
]);

it('creates a cron job and an ACL through the CRUD and the API as the model does', function (string $surface): void {
    $path = ($surface === 'api' ? '/api/v1/' : '/app/crud/') . 'insert/core/';
    $person = holderOf([CronJob::class]);
    $headers = signedInOn($surface, $person, (new CronJob)->getTable());

    $this->postJson($path . 'cron_jobs', ['name' => 'a job', 'command' => 'inspire', 'parameters' => ['--no-ansi'], 'schedule' => '0 0 * * *', 'is_active' => true], $headers)->assertForbidden();
    expect(CronJob::query()->where('name', 'a job')->exists())->toBeFalse();

    ImportTestKit::forgetTheRequest();
    $person = holderOf([ACL::class]);
    $own = $person->roles()->sole();
    $other = roleWith('other');
    $permission = ImportTestKit::permission('default.core_tags.select');
    $headers = signedInOn($surface, $person, (new ACL)->getTable());
    $create = fn (Role $role): int => $this->postJson($path . 'ACL', [
        'role_id' => $role->getKey(), 'permission_id' => $permission->getKey(), 'unrestricted' => true, 'priority' => 1, 'is_active' => true,
    ], $headers)->getStatusCode();

    expect($create($own))->toBe(403)
        ->and($create($other))->toBe(201)
        ->and(ACL::query()->pluck('role_id')->all())->toBe([$other->getKey()]);
})->with(['web', 'api']);

it('sets up the second factor and the passkeys of one\'s own account', function (): void {
    $superadmin = ImportTestKit::superAdmin();
    $superadmin = AppUser::query()->findOrFail($superadmin->getKey());

    asPerson($superadmin, static fn (): mixed => resolve(EnableTwoFactorAuthentication::class)($superadmin));
    expect(accountRow($superadmin)->two_factor_secret)->not->toBeNull();

    $key = asPerson($superadmin, static fn (): Passkey => $superadmin->passkeys()->create(['name' => 'key', 'credential_id' => 'id', 'credential' => []]));
    $person = holderOf([User::class]);

    expect(static fn (): mixed => asPerson($person, static fn (): ?bool => $key->fresh()->delete()))->toThrow(AuthorizationException::class);
    asPerson($superadmin, static fn (): ?bool => $key->delete());
    expect(DB::table('core_passkeys')->count())->toBe(0);
});

it('refuses the row of an import that changes a superadmin, and takes the others', function (): void {
    $superadmin = ImportTestKit::superAdmin();
    $user = ImportTestKit::person();
    $before = accountRow($superadmin);
    $session = ImportTestKit::session(holderOf([User::class]), 'core.user', "name,email,password\nChanged,{$superadmin->email},An0ther!Passw0rd\nChanged,{$user->email},An0ther!Passw0rd\n");

    ProcessImportSessionJob::dispatch($session->id);
    ImportTestKit::work();

    expect($session->refresh()->only('updated_rows', 'failed_rows'))->toBe(['updated_rows' => 1, 'failed_rows' => 1])
        ->and(accountRow($superadmin))->toEqual($before)
        ->and(accountRow($user)->name)->toBe('Changed');
});

it('lets a superadmin change their own profile and password with the forms of the site', function (): void {
    $superadmin = ImportTestKit::superAdmin();
    $superadmin->forceFill(['password' => 'Aa1!Current-Passw0rd'])->save();
    ImportTestKit::signIn(AppUser::query()->findOrFail($superadmin->getKey()));

    $this->putJson(route('user-profile-information.update'), ['id' => $superadmin->getKey(), 'name' => 'Renamed', 'username' => $superadmin->username, 'email' => $superadmin->email])->assertSuccessful();
    $this->putJson(route('user-password.update'), ['current_password' => 'Aa1!Current-Passw0rd', 'password' => 'Bb2!Another-Passw0rd', 'password_confirmation' => 'Bb2!Another-Passw0rd'])->assertSuccessful();

    expect(accountRow($superadmin)->name)->toBe('Renamed')
        ->and(Hash::check('Bb2!Another-Passw0rd', accountRow($superadmin)->password))->toBeTrue();
});

it('resets the password of a superadmin with the link they were sent', function (): void {
    $superadmin = ImportTestKit::superAdmin();
    $token = Password::broker()->createToken($superadmin);
    ImportTestKit::forgetTheRequest();

    $this->postJson(route('password.update'), ['token' => $token, 'email' => $superadmin->email, 'password' => 'Bb2!Another-Passw0rd', 'password_confirmation' => 'Bb2!Another-Passw0rd'])->assertSuccessful();

    expect(Hash::check('Bb2!Another-Passw0rd', accountRow($superadmin)->password))->toBeTrue();
});

it('leaves the names and the guards of roles and permissions, and the role of the superadmin, to a superadmin', function (Closure $write): void {
    ImportTestKit::superAdmin();
    $role = roleWith('ordinary');
    roleWith('above');
    $permission = ImportTestKit::permission('default.core_tags.update');
    $superadmin_role = Role::findByName((string) config('permission.roles.superadmin'), 'web');
    $rows = static fn (): array => [DB::table('vend_roles')->orderBy('id')->get(['id', 'name', 'guard_name', 'description', 'parent_id', 'deleted_at'])->toArray(), DB::table('vend_permissions')->orderBy('id')->pluck('name', 'id')->all()];
    $person = holderOf([Role::class, Permission::class]);
    $before = $rows();

    expect(static fn (): mixed => asPerson($person, static fn (): mixed => $write($role, $permission, $superadmin_role)))->toThrow(AuthorizationException::class)
        ->and($rows())->toEqual($before);

    asPerson(ImportTestKit::superAdmin(), static fn (): mixed => $write($role->fresh(), $permission->fresh(), $superadmin_role->fresh()));
    expect($rows())->not->toEqual($before);
})->with([
    'a new role with the name of the superadmin' => [static fn (): mixed => Role::query()->create(['name' => (string) config('permission.roles.superadmin'), 'guard_name' => 'api'])],
    'the name of the superadmin in capitals' => [static fn (): mixed => Role::query()->create(['name' => mb_strtoupper((string) config('permission.roles.superadmin')), 'guard_name' => 'api'])],
    'the name of a role' => [static fn (Role $role): mixed => $role->update(['name' => 'renamed'])],
    'the guard of a role' => [static fn (Role $role): mixed => $role->update(['guard_name' => 'api'])],
    'the role above a role' => [static fn (Role $role): mixed => $role->forceFill(['parent_id' => Role::findByName('above', 'web')->getKey()])->save()],
    'the name of a permission' => [static fn (Role $role, Permission $permission): mixed => $permission->update(['name' => 'default.core_tags.renamed'])],
    'the guard of a permission' => [static fn (Role $role, Permission $permission): mixed => $permission->update(['name' => 'default.core_tags.moved', 'guard_name' => 'admin'])],
    'the deletion of a permission' => [static fn (Role $role, Permission $permission): mixed => $permission->delete()],
    'the description of the role of the superadmin' => [static fn (Role $role, Permission $permission, Role $superadmin): mixed => $superadmin->update(['description' => 'changed'])],
    'the deletion of the role of the superadmin' => [static fn (Role $role, Permission $permission, Role $superadmin): mixed => $superadmin->delete()],
]);

it('writes the rest of a role, and makes new ones, with the permission of the table', function (): void {
    $role = roleWith('ordinary');

    asPerson(holderOf([Role::class]), static function () use ($role): void {
        $role->update(['description' => 'told']);
        Role::query()->create(['name' => 'made', 'guard_name' => 'web']);
        Role::query()->where('name', 'made')->sole()->delete();
    });

    expect($role->fresh()->description)->toBe('told')
        ->and(Role::query()->withTrashed()->where('name', 'made')->sole()->deleted_at)->not->toBeNull();
});

it('gives and takes the roles whose permissions the person holds', function (Closure $role, bool $allowed): void {
    $user = ImportTestKit::person();
    $user->roles()->detach();
    $role = $role();
    $person = holderOf([User::class], 'default.core_tags.select');
    $roles = static fn (): array => DB::table('vend_model_has_roles')->where('model_id', $user->getKey())->pluck('role_id')->all();
    $give = static fn (): mixed => asPerson($person, static fn (): mixed => AppUser::query()->findOrFail($user->getKey())->roles()->sync([$role->getKey()]));
    $take = static fn (): mixed => asPerson($person, static fn (): mixed => AppUser::query()->findOrFail($user->getKey())->roles()->sync([]));

    if ($allowed) {
        $give();
        expect($roles())->toBe([$role->getKey()]);
        $take();
        expect($roles())->toBe([]);

        return;
    }

    expect($give)->toThrow(AuthorizationException::class)->and($roles())->toBe([]);
    $user->roles()->attach($role);
    expect($take)->toThrow(AuthorizationException::class)->and($roles())->toBe([$role->getKey()]);
})->with([
    'a role without permissions' => [static fn (): Role => roleWith('ordinary'), true],
    'a role with a permission they hold' => [static fn (): Role => roleWith('ordinary', 'default.core_tags.select'), true],
    'a role with another permission' => [static fn (): Role => roleWith('ordinary', 'default.core_tags.select', 'default.core_tags.update'), false],
    'a role below one with another permission' => [static function (): Role {
        $role = roleWith('ordinary', 'default.core_tags.select');
        $role->forceFill(['parent_id' => roleWith('above', 'default.core_tags.update')->getKey()])->save();

        return $role->fresh();
    }, false],
    'the role of the superadmin' => [static fn (): Role => Role::findOrCreate((string) config('permission.roles.superadmin'), 'web'), false],
]);

it('does not let a person change their own roles', function (string $method): void {
    $person = holderOf([User::class, Role::class], 'default.core_tags.select');
    $role = $method === 'attach' ? roleWith('ordinary', 'default.core_tags.select') : $person->roles()->sole();

    expect(static fn (): mixed => asPerson($person, static fn (): mixed => $person->roles()->{$method}($role->getKey())))->toThrow(AuthorizationException::class)
        ->and(asPerson(ImportTestKit::superAdmin(), static fn (): mixed => $person->roles()->sync([$role->getKey()])))->toBeArray();
})->with(['attach', 'detach']);

it('changes the permissions of a role within those the person holds', function (Closure $role, string $permission, bool $allowed): void {
    ImportTestKit::permission('default.core_tags.update');
    $person = holderOf([Role::class], 'default.core_tags.select');
    $role = $role($person);
    $key = ImportTestKit::permission($permission)->getKey();
    $held = static fn (): array => DB::table('vend_role_has_permissions')->where('role_id', $role->getKey())->orderBy('permission_id')->pluck('permission_id')->all();
    $before = $held();

    foreach ([
        static fn (): mixed => $role->permissions()->toggle([$key]),
        static fn (): mixed => $role->fresh()->permissions->contains($key) ? $role->fresh()->revokePermissionTo(Permission::query()->findOrFail($key)) : $role->fresh()->givePermissionTo(Permission::query()->findOrFail($key)),
        static fn (): mixed => Permission::query()->findOrFail($key)->roles()->toggle([$role->getKey()]),
    ] as $write) {
        $at_first = $held();

        if ($allowed) {
            asPerson($person, $write);
            expect($held())->not->toBe($at_first);
        } else {
            expect(static fn (): mixed => asPerson($person, $write))->toThrow(AuthorizationException::class)
                ->and($held())->toBe($before);
        }
    }
})->with([
    'a permission they hold' => [static fn (): Role => roleWith('ordinary'), 'default.core_tags.select', true],
    'another permission' => [static fn (): Role => roleWith('ordinary'), 'default.core_tags.update', false],
    'another permission the role has' => [static fn (): Role => roleWith('ordinary', 'default.core_tags.update'), 'default.core_tags.update', false],
    'a permission they hold, on a role above them' => [static fn (): Role => roleWith('ordinary', 'default.core_tags.update'), 'default.core_tags.select', false],
    'a permission they hold, on a role of theirs' => [static fn (User $person): Role => $person->roles()->sole(), 'default.core_tags.select', false],
]);

it('gives a user no permission the person does not hold, and none to themselves', function (): void {
    $person = holderOf([User::class], 'default.core_tags.select');
    $user = ImportTestKit::person();
    ImportTestKit::permission('default.core_tags.update');

    asPerson($person, static fn (): mixed => $user->givePermissionTo('default.core_tags.select'));

    expect($user->permissions()->pluck('name')->all())->toBe(['default.core_tags.select'])
        ->and(static fn (): mixed => asPerson($person, static fn (): mixed => $user->givePermissionTo('default.core_tags.update')))->toThrow(AuthorizationException::class)
        ->and(static fn (): mixed => asPerson($person, static fn (): mixed => $person->givePermissionTo('default.core_tags.select')))->toThrow(AuthorizationException::class);
});

it('leaves the rows that narrow a person to somebody else', function (Closure $scope, bool $theirs): void {
    $person = holderOf([ACL::class], 'default.core_tags.select');
    $acl = new ACL;
    $acl->setSkipValidation(true);
    $acl->forceFill([
        'permission_id' => ImportTestKit::permission('default.core_tags.select')->getKey(), 'role_id' => null,
        'filters' => new FiltersGroup([new Filter('id', 1, FilterOperator::Equals)]), 'unrestricted' => false, 'priority' => 10, 'is_active' => true,
        ...$scope($person),
    ])->save();

    foreach ([
        static fn (): mixed => ACL::query()->findOrFail($acl->getKey())->forceFill(['is_active' => false])->save(),
        static function () use ($acl): bool {
            $copy = $acl->replicate();
            $copy->setSkipValidation(true);

            return $copy->save();
        },
        static fn (): mixed => ACL::query()->findOrFail($acl->getKey())->delete(),
    ] as $write) {
        $theirs
            ? expect(static fn (): mixed => asPerson($person, $write))->toThrow(AuthorizationException::class)
            : asPerson($person, $write);
    }

    expect(DB::table($acl->getTable())->where('id', $acl->getKey())->value('deleted_at') === null)->toBe($theirs);
})->with([
    'of a role of theirs' => [static fn (User $person): array => ['role_id' => $person->roles()->sole()->getKey()], true],
    'of the role above theirs' => [static function (User $person): array {
        $above = roleWith('above');
        $person->roles()->sole()->forceFill(['parent_id' => $above->getKey()])->save();

        return ['role_id' => $above->getKey()];
    }, true],
    'of everybody, on a permission they hold' => [static fn (): array => [], true],
    'of another role' => [static fn (): array => ['role_id' => roleWith('ordinary')->getKey()], false],
    'of everybody, on a permission they do not hold' => [static fn (): array => ['permission_id' => ImportTestKit::permission('default.core_tags.update')->getKey()], false],
]);

it('does not turn the rows of another role into their own', function (): void {
    $person = holderOf([ACL::class], 'default.core_tags.select');
    $acl = new ACL;
    $acl->setSkipValidation(true);
    $acl->forceFill(['permission_id' => ImportTestKit::permission('default.core_tags.select')->getKey(), 'role_id' => roleWith('ordinary')->getKey(), 'unrestricted' => true, 'priority' => 10, 'is_active' => true])->save();

    expect(static fn (): mixed => asPerson($person, static fn (): mixed => $acl->forceFill(['role_id' => $person->roles()->sole()->getKey()])->save()))->toThrow(AuthorizationException::class);
});

it('leaves the commands of the scheduler to a superadmin', function (Closure $write): void {
    $job = CronJob::factory()->create();
    $person = holderOf([CronJob::class]);
    $rows = static fn (): array => DB::table($job->getTable())->orderBy('id')->get()->toArray();
    $before = $rows();

    expect(static fn (): mixed => asPerson($person, static fn (): mixed => $write($job)))->toThrow(AuthorizationException::class)
        ->and($rows())->toEqual($before);

    asPerson(ImportTestKit::superAdmin(), static fn (): mixed => $write($job->fresh()));
    expect($rows())->not->toEqual($before);
})->with([
    'a new one' => [static fn (): mixed => CronJob::factory()->create()],
    'a change' => [static fn (CronJob $job): mixed => $job->update(['command' => 'about'])],
    'a deletion' => [static fn (CronJob $job): mixed => $job->delete()],
]);

it('issues a service account a token for who holds all it holds', function (): void {
    $service = visitorOfTheApi();
    $person = holderOf([User::class]);
    $give = static function (string $permission) use ($person): void {
        $person->assignRole(Role::findOrCreate('api_' . $permission, 'api')->givePermissionTo(Permission::findOrCreate($permission, 'api')));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    };
    $issue = static fn (User $by): mixed => asPerson($by, static fn (): mixed => app(ApiTokenService::class)->issue($service, 'machine', ['default.core_tags.select'], null, null));

    $give('default.core_tags.select');
    expect(static fn (): mixed => $issue($person))->toThrow(AuthorizationException::class)
        ->and($service->tokens()->count())->toBe(0);

    $give('default.core_tags.update');
    expect($issue($person->fresh())->accessToken->abilities)->toBe(['default.core_tags.select'])
        ->and($issue(ImportTestKit::superAdmin())->accessToken->abilities)->toBe(['default.core_tags.select'])
        ->and($service->tokens()->count())->toBe(2);
});

/**
 * A service account with two permissions of the API.
 */
function visitorOfTheApi(): AppUser
{
    $role = Role::findOrCreate('api_whole', 'api');

    foreach (['select', 'update'] as $operation) {
        $role->givePermissionTo(Permission::findOrCreate('default.core_tags.' . $operation, 'api'));
    }

    $service = AppUser::query()->create([...User::factory()->raw(), 'is_service_account' => true]);
    $service->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $service->fresh();
}

it('asks for a restore and for a deletion for good their own permission', function (string $operation, bool $allowed, Closure $write): void {
    $field = new Field();
    $field->forceFill(['name' => 'binned', 'type' => FieldType::Text, 'options' => [], 'is_slug' => false, 'is_active' => true])->save();
    $field->delete();
    array_map(static fn (string $name) => ImportTestKit::permission('default.core_fields.' . $name), OPERATIONS_ON_A_TABLE);
    // With `approve`, or the change would wait for who has it.
    $person = ImportTestKit::person('default.core_fields.select', 'default.core_fields.approve', 'default.core_fields.' . $operation);

    $change = static fn (): mixed => asPerson($person, static fn (): mixed => $write(Field::query()->withTrashed()->findOrFail($field->getKey())));

    $allowed ? $change() : expect($change)->toThrow(AuthorizationException::class);
    expect(Field::query()->onlyTrashed()->whereKey($field->getKey())->exists())->toBe(! $allowed);
})->with([
    'a restore with restore' => ['restore', true, fn (Field $field) => $field->restore()],
    'a restore with update' => ['update', false, fn (Field $field) => $field->restore()],
    'a restore that changes more with restore' => ['restore', false, fn (Field $field) => $field->forceFill(['name' => 'renamed'])->restore()],
    'a deletion for good with forceDelete' => ['forceDelete', true, fn (Field $field) => $field->forceDelete()],
    'a deletion for good with delete' => ['delete', false, fn (Field $field) => $field->forceDelete()],
]);

it('records the login of a superadmin where somebody else was signed in', function (): void {
    $superadmin = ImportTestKit::superAdmin();
    $person = holderOf([User::class]);

    asPerson($person, static fn () => event(new Login('admin', $superadmin, false)));

    expect(accountRow($superadmin)->last_login_at)->not->toBeNull();
});
