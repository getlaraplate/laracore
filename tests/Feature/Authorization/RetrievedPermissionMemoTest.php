<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\CronJob;
use Modules\Core\Models\Permission;
use Modules\Core\Models\Role;
use Modules\Core\Models\User;
use Modules\Core\Support\PermissionName;
use Modules\Core\Tests\Stubs\Auth\CountingUserStub;

uses(RefreshDatabase::class);

/**
 * @return array{permissions: int, assignments: int}
 */
function countAuthorizationQueries(Closure $callback): array
{
    DB::enableQueryLog();
    DB::flushQueryLog();

    $callback();

    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    $permissions = Permission::query()->getModel()->getTable();
    $assignments = ['model_has_permissions', 'model_has_roles', 'role_has_permissions'];

    return [
        'permissions' => count(array_filter($queries, static fn (string $q): bool => str_contains($q, 'select exists') && str_contains($q, $permissions))),
        'assignments' => count(array_filter($queries, static fn (string $q): bool => array_filter($assignments, static fn (string $t): bool => str_contains($q, $t)) !== [])),
    ];
}

function hydrateCronJobs(int $times): void
{
    for ($i = 0; $i < $times; $i++) {
        CronJob::query()->get();
    }
}

beforeEach(function (): void {
    $this->selectName = PermissionName::forModel(new CronJob(), 'select');
    Permission::query()->firstOrCreate(['name' => $this->selectName, 'guard_name' => 'web']);

    $this->user = User::factory()->create();

    foreach (range(1, 100) as $i) {
        CronJob::query()->insert(['name' => 'job-' . $i, 'command' => 'x', 'schedule' => '* * * * *', 'parameters' => '[]', 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
    }
});

it('asks the permission existence and the user permission once for a hundred rows', function (): void {
    $user = CountingUserStub::query()->findOrFail($this->user->getKey());
    $user->givePermissionTo($this->selectName);
    Auth::login(CountingUserStub::query()->findOrFail($this->user->getKey()));
    CountingUserStub::$permissionChecks = 0;

    $counts = countAuthorizationQueries(function (): void {
        expect(CronJob::query()->get())->toHaveCount(100);
    });

    expect($counts['permissions'])->toBeLessThanOrEqual(1)
        ->and(CountingUserStub::$permissionChecks)->toBe(1);
});

it('sees a newly granted permission on the next hydration in the same process', function (): void {
    Auth::login(User::query()->findOrFail($this->user->getKey()));

    expect(fn () => CronJob::query()->first())->toThrow(Illuminate\Auth\Access\AuthorizationException::class);

    $this->user->givePermissionTo($this->selectName);
    Auth::login(User::query()->findOrFail($this->user->getKey()));

    expect(CronJob::query()->first())->not->toBeNull();

    $this->user->revokePermissionTo($this->selectName);
    Auth::login(User::query()->findOrFail($this->user->getKey()));

    expect(fn () => CronJob::query()->first())->toThrow(Illuminate\Auth\Access\AuthorizationException::class);
});

it('never shares a decision between two users', function (): void {
    $granted = $this->user;
    $denied = User::factory()->create();
    $granted->givePermissionTo($this->selectName);

    Auth::login(User::query()->findOrFail($granted->getKey()));
    expect(CronJob::query()->first())->not->toBeNull();

    Auth::login(User::query()->findOrFail($denied->getKey()));
    expect(fn () => CronJob::query()->first())->toThrow(Illuminate\Auth\Access\AuthorizationException::class);
});

it('runs the existence query again after a permission is created', function (): void {
    $other = PermissionName::forModel(new Role(), 'select');
    Auth::login(User::query()->findOrFail($this->user->getKey()));
    $this->user->givePermissionTo($this->selectName);
    Auth::login(User::query()->findOrFail($this->user->getKey()));

    CronJob::query()->first();
    $warm = countAuthorizationQueries(fn () => CronJob::query()->first());
    expect($warm['permissions'])->toBe(0);

    Permission::query()->firstOrCreate(['name' => $other, 'guard_name' => 'web']);

    $after = countAuthorizationQueries(fn () => CronJob::query()->first());
    expect($after['permissions'])->toBe(1);
});
