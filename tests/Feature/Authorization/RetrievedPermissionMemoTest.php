<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Listeners\FlushAuthorizationMemosBeforeJob;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\DynamicEntity;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Auth\CountingUserStub;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->selectName = PermissionName::forModel(new CronJob(), 'select');
    $this->permission = Permission::query()->firstOrCreate(['name' => $this->selectName, 'guard_name' => 'web']);

    $this->user = User::factory()->create();
    $this->login = fn (?User $user = null) => Auth::login(User::query()->findOrFail(($user ?? $this->user)->getKey()));
    $this->canRead = function (): bool {
        try {
            CronJob::query()->first();

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    };

    foreach (range(1, 100) as $i) {
        CronJob::query()->insert(['name' => 'job-' . $i, 'command' => 'x', 'schedule' => '* * * * *', 'parameters' => '[]', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
});

it('asks the permission existence and the user permission once for a hundred rows', function (): void {
    $user = CountingUserStub::query()->findOrFail($this->user->getKey());
    $user->givePermissionTo($this->selectName);
    Auth::login(CountingUserStub::query()->findOrFail($this->user->getKey()));
    CountingUserStub::$permissionChecks = 0;

    DB::enableQueryLog();
    DB::flushQueryLog();
    expect(CronJob::query()->get())->toHaveCount(100);
    $existence_queries = array_filter(
        array_column(DB::getQueryLog(), 'query'),
        fn (string $query): bool => str_contains($query, 'select exists') && str_contains($query, $this->permission->getTable()),
    );
    DB::disableQueryLog();

    expect(count($existence_queries))->toBeLessThanOrEqual(1)
        ->and(CountingUserStub::$permissionChecks)->toBe(1);
});

it('sees a newly granted permission on the next hydration in the same process', function (): void {
    ($this->login)();

    expect(($this->canRead)())->toBeFalse();

    // Nobody gives themselves a permission: the change is made by somebody else.
    Auth::logout();
    $this->user->givePermissionTo($this->selectName);
    ($this->login)();

    expect(($this->canRead)())->toBeTrue();

    // Nobody gives themselves a permission: the change is made by somebody else.
    Auth::logout();
    $this->user->revokePermissionTo($this->selectName);
    ($this->login)();

    expect(($this->canRead)())->toBeFalse();
});

it('sees a permission given to a role the user holds', function (): void {
    $role = Role::query()->firstOrCreate(['name' => 'reader', 'guard_name' => 'web']);
    $this->user->assignRole($role);
    ($this->login)();

    expect(($this->canRead)())->toBeFalse();

    // Nobody gives themselves a permission: the change is made by somebody else.
    Auth::logout();
    $role->givePermissionTo($this->selectName);
    ($this->login)();

    expect(($this->canRead)())->toBeTrue();
});

it('never shares a decision between two users', function (): void {
    $denied = User::factory()->create();
    $this->user->givePermissionTo($this->selectName);

    ($this->login)();
    expect(($this->canRead)())->toBeTrue();

    ($this->login)($denied);
    expect(($this->canRead)())->toBeFalse();
});

it('never shares a decision between two tokens of one user with different abilities', function (): void {
    $this->user->givePermissionTo($this->selectName);
    $allowing = $this->user->createToken('allowing', [$this->selectName])->accessToken;
    $narrowing = $this->user->createToken('narrowing', ['other.ability'])->accessToken;

    Auth::login(User::query()->findOrFail($this->user->getKey())->withAccessToken($allowing));
    expect(($this->canRead)())->toBeTrue();

    Auth::login(User::query()->findOrFail($this->user->getKey())->withAccessToken($narrowing));
    expect(($this->canRead)())->toBeFalse();
});

it('never shares a decision between the web and the api guard', function (): void {
    $this->user->givePermissionTo($this->selectName);

    Auth::login(User::query()->findOrFail($this->user->getKey()));
    expect(($this->canRead)())->toBeTrue();

    Auth::shouldUse('api');
    Auth::guard('api')->setUser(User::query()->findOrFail($this->user->getKey()));

    try {
        expect(($this->canRead)())->toBeFalse();
    } finally {
        Auth::shouldUse('web');
    }
});

it('never shares a decision between two tables served by one model class', function (): void {
    foreach (['dyn_a', 'dyn_b'] as $table) {
        Permission::query()->firstOrCreate(['name' => PermissionName::build('default', $table, 'select'), 'guard_name' => 'web']);
    }
    $this->user->givePermissionTo(PermissionName::build('default', 'dyn_a', 'select'));
    ($this->login)();

    $hydrate = function (string $table): bool {
        $entity = new DynamicEntity();
        $entity->setTable($table);

        try {
            $entity->newFromBuilder(['id' => 1]);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    };

    expect($hydrate('dyn_a'))->toBeTrue()
        ->and($hydrate('dyn_b'))->toBeFalse();
});

it('runs the existence query again after a permission is created', function (): void {
    $other = PermissionName::forModel(new Role(), 'select');
    $this->user->givePermissionTo($this->selectName);
    ($this->login)();

    $existenceQueries = function (): int {
        DB::enableQueryLog();
        DB::flushQueryLog();
        CronJob::query()->first();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return count(array_filter($queries, fn (string $query): bool => str_contains($query, 'select exists') && str_contains($query, $this->permission->getTable())));
    };

    CronJob::query()->first();
    expect($existenceQueries())->toBe(0);

    Permission::query()->firstOrCreate(['name' => $other, 'guard_name' => 'web']);

    expect($existenceQueries())->toBe(1);
});

it('flushes the memos before a job on a real connection and skips the sync connection', function (): void {
    ($this->login)();
    expect(($this->canRead)())->toBeFalse();

    // A direct pivot insert fires no event: only the job listener can drop the remembered refusal.
    DB::table(config('permission.table_names.model_has_permissions'))->insert([
        'permission_id' => $this->permission->getKey(),
        'model_type' => $this->user->getMorphClass(),
        config('permission.column_names.model_morph_key') => $this->user->getKey(),
    ]);
    app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    ($this->login)();

    $job = Mockery::mock(Illuminate\Contracts\Queue\Job::class);
    new FlushAuthorizationMemosBeforeJob()->handle(new JobProcessing('sync', $job));
    expect(($this->canRead)())->toBeFalse();

    new FlushAuthorizationMemosBeforeJob()->handle(new JobProcessing('redis', $job));
    expect(($this->canRead)())->toBeTrue();
});
