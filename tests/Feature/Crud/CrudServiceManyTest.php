<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Http\Requests\ModifyRequest;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Crud\CrudService;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\HttpContext;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    HttpContext::pretendHttpRequest();

    foreach (['insert', 'update', 'delete', 'activate', 'inactivate', 'lock', 'unlock'] as $verb) {
        Route::post(sprintf('/__many-service/%s/{module}/{entity}', $verb), static fn (ModifyRequest $request): array => app(CrudService::class)->many($request->parsedMany())->data)->middleware('web');
    }
});

function manyServiceSuperadmin(): User
{
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('superadmin', 'web'));

    return $actor;
}

/**
 * A caller holding the given permissions of the settings table, with an optional row ACL on `update`: ids above $threshold.
 *
 * @param  list<string>  $operations
 */
function manyServiceCaller(array $operations, ?int $updateThreshold = null): User
{
    $role = Role::query()->create(['name' => 'many_service_' . uniqid(), 'guard_name' => 'web']);

    foreach (['select', ...$operations] as $operation) {
        $permission = Permission::query()->firstOrCreate(['name' => PermissionName::forModel(new Setting(), $operation), 'guard_name' => 'web']);
        $role->givePermissionTo($permission);

        if ($operation === 'update' && $updateThreshold !== null) {
            $acl = new ACL;
            $acl->setSkipValidation(true);
            $acl->forceFill([
                'permission_id' => $permission->id,
                'role_id' => $role->id,
                'filters' => new FiltersGroup([new Filter('id', $updateThreshold, FilterOperator::Great)]),
                'unrestricted' => false,
                'priority' => 10,
                'is_active' => true,
            ]);
            $acl->save();
        }
    }

    $caller = User::factory()->create();
    $caller->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $caller;
}

/**
 * @return list<int>
 */
function manyServiceSettings(int $count): array
{
    $ids = [];

    foreach (range(1, $count) as $i) {
        $ids[] = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'many_service_' . $i . '_' . uniqid(), 'type' => 'string', 'value' => 'old', 'choices' => null])->getKey();
    }

    return $ids;
}

/**
 * @return list<array{index: int, id: int|string|null, status: string, error?: string}>
 */
function manyServiceRun(mixed $test, string $verb, mixed $body, string $entity = 'settings'): array
{
    return $test->postJson(sprintf('/__many-service/%s/core/%s', $verb, $entity), $body)->assertOk()->json();
}

it('reports one outcome per record, in the order given, and writes only what is allowed', function (): void {
    $ids = manyServiceSettings(4);
    $this->actingAs(manyServiceCaller(['update'], $ids[1]));
    $missing = max($ids) + 1000;

    $outcomes = manyServiceRun($this, 'update', ['id' => [$ids[3], $ids[0], $missing, $ids[2], $ids[1]], 'description' => 'many edit']);

    expect($outcomes)->toBe([
        ['index' => 0, 'id' => $ids[3], 'status' => 'applied'],
        ['index' => 1, 'id' => $ids[0], 'status' => 'not_found'],
        ['index' => 2, 'id' => $missing, 'status' => 'not_found'],
        ['index' => 3, 'id' => $ids[2], 'status' => 'applied'],
        ['index' => 4, 'id' => $ids[1], 'status' => 'not_found'],
    ])
        ->and(Setting::query()->whereKey([$ids[2], $ids[3]])->pluck('description')->all())->toBe(['many edit', 'many edit'])
        ->and(Setting::query()->whereKey([$ids[0], $ids[1]])->pluck('description')->all())->not->toContain('many edit');
});

it('gives each record of a list its own patch', function (): void {
    $ids = manyServiceSettings(2);
    $this->actingAs(manyServiceSuperadmin());

    $outcomes = manyServiceRun($this, 'update', [['id' => $ids[0], 'description' => 'first'], ['id' => $ids[1], 'description' => 'second']]);

    expect(array_column($outcomes, 'status'))->toBe(['applied', 'applied'])
        ->and(Setting::query()->whereKey($ids[0])->value('description'))->toBe('first')
        ->and(Setting::query()->whereKey($ids[1])->value('description'))->toBe('second');
});

it('captures an edit of an approved model per record, as the single edit is', function (): void {
    $ids = manyServiceSettings(2);
    $this->actingAs(manyServiceCaller(['update']));

    $outcomes = manyServiceRun($this, 'update', ['id' => $ids, 'value' => 'changed']);

    expect(array_column($outcomes, 'status'))->toBe(['captured', 'captured'])
        ->and(Setting::query()->whereKey($ids)->pluck('value')->unique()->all())->toBe(['old'])
        ->and(Modification::query()->where('modifiable_type', Setting::class)->whereIn('modifiable_id', $ids)->count())->toBe(2);
});

it('refuses a record whose change the model refuses and goes on with the others', function (): void {
    $ids = manyServiceSettings(3);
    $this->actingAs(manyServiceSuperadmin());

    $outcomes = manyServiceRun($this, 'update', ['id' => $ids, 'name' => 'many_same_name']);

    expect(array_column($outcomes, 'status'))->toBe(['applied', 'refused', 'refused'])
        ->and($outcomes[1])->toHaveKey('error')
        ->and(Setting::query()->where('name', 'many_same_name')->count())->toBe(1);
});

it('inactivates and activates records', function (): void {
    $ids = manyServiceSettings(2);
    $this->actingAs(manyServiceSuperadmin());

    $first = manyServiceRun($this, 'inactivate', ['id' => [$ids[0], $ids[1]]]);

    expect(array_column($first, 'status'))->toBe(['applied', 'applied'])
        ->and(Setting::withTrashed()->whereKey($ids)->whereNotNull('deleted_at')->count())->toBe(2)
        ->and(array_column(manyServiceRun($this, 'activate', ['id' => [$ids[0]]]), 'status'))->toBe(['applied']);
})->skip(fn (): bool => ! in_array(Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive(Setting::class), true), 'Setting is not soft deletable');

it('deletes records for good and says so for a missing one', function (): void {
    $ids = manyServiceSettings(2);
    $this->actingAs(manyServiceSuperadmin());
    $missing = max($ids) + 1000;

    $outcomes = manyServiceRun($this, 'delete', ['id' => [$ids[0], $missing]]);

    expect(array_column($outcomes, 'status'))->toBe(['applied', 'not_found'])
        ->and(Setting::query()->whereKey($ids[0])->exists())->toBeFalse()
        ->and(Setting::query()->whereKey($ids[1])->exists())->toBeTrue();
});

it('creates each record of a list and reports the key it was given', function (): void {
    $this->actingAs(manyServiceSuperadmin());
    $body = static fn (string $name): array => ['name' => $name . uniqid(), 'type' => 'string', 'group_name' => 'many', 'description' => 'd', 'encrypted' => false, 'value' => 'v'];

    $outcomes = manyServiceRun($this, 'insert', [$body('many_a_'), $body('many_b_'), ['name' => 'many_invalid']]);

    expect(array_column($outcomes, 'status'))->toBe(['applied', 'applied', 'refused'])
        ->and(array_column($outcomes, 'index'))->toBe([0, 1, 2])
        ->and($outcomes[0]['id'])->toBeInt()
        ->and($outcomes[2]['id'])->toBeNull()
        ->and(Setting::query()->whereKey([$outcomes[0]['id'], $outcomes[1]['id']])->count())->toBe(2);
});

it('captures the creation of an approved model and reports no key', function (): void {
    $this->actingAs(manyServiceCaller(['insert']));

    $outcomes = manyServiceRun($this, 'insert', [['name' => 'many_pending_' . uniqid(), 'type' => 'string', 'group_name' => 'many', 'description' => 'd', 'encrypted' => false, 'value' => 'v']]);

    expect($outcomes)->toHaveCount(1)
        ->and($outcomes[0]['status'])->toBe('captured')
        ->and($outcomes[0]['id'])->toBeNull();
});

it('stops the whole request before any record when the caller lacks the permission of the verb', function (string $verb, mixed $body): void {
    $ids = manyServiceSettings(2);
    $this->actingAs(manyServiceCaller([]));

    $this->postJson(sprintf('/__many-service/%s/core/settings', $verb), is_callable($body) ? $body($ids) : $body)->assertForbidden();

    expect(Setting::query()->whereKey($ids)->count())->toBe(2)
        ->and(Setting::query()->whereKey($ids)->pluck('description')->all())->not->toContain('nope');
})->with([
    'update' => ['update', static fn (array $ids): array => ['id' => $ids, 'description' => 'nope']],
    'delete' => ['delete', static fn (array $ids): array => ['id' => $ids]],
    'insert' => ['insert', [['name' => 'many_nope']]],
]);

it('refuses a record locked by someone else with a reason, not a server error', function (): void {
    $owner = User::factory()->create();
    $locked = Role::query()->create(['name' => 'many_locked_' . uniqid(), 'guard_name' => 'web']);
    $locked->lock($owner);
    $free = Role::query()->create(['name' => 'many_free_' . uniqid(), 'guard_name' => 'web']);
    $this->actingAs(manyServiceSuperadmin());

    $outcomes = manyServiceRun($this, 'update', ['id' => [$locked->getKey(), $free->getKey()], 'description' => 'many edit'], 'roles');

    expect(array_column($outcomes, 'status'))->toBe(['refused', 'applied'])
        ->and($outcomes[0]['error'])->not->toBe('')
        ->and(Role::query()->whereKey($free->getKey())->value('description'))->toBe('many edit')
        ->and(Role::query()->whereKey($locked->getKey())->value('description'))->not->toBe('many edit');
});

it('locks and unlocks each record of a list', function (): void {
    $roles = [
        Role::query()->create(['name' => 'many_lock_a_' . uniqid(), 'guard_name' => 'web']),
        Role::query()->create(['name' => 'many_lock_b_' . uniqid(), 'guard_name' => 'web']),
    ];
    $ids = array_map(static fn (Role $role): int => (int) $role->getKey(), $roles);
    $this->actingAs(manyServiceSuperadmin());

    $locked = manyServiceRun($this, 'lock', ['id' => [...$ids, max($ids) + 1000], 'freeze' => true], 'roles');

    expect(array_column($locked, 'status'))->toBe(['applied', 'applied', 'not_found'])
        ->and(Role::query()->whereKey($ids)->get()->every(static fn (Role $role): bool => $role->isLocked()))->toBeTrue();

    $unlocked = manyServiceRun($this, 'unlock', ['id' => $ids], 'roles');

    expect(array_column($unlocked, 'status'))->toBe(['applied', 'applied'])
        ->and(Role::query()->whereKey($ids)->get()->some(static fn (Role $role): bool => $role->isLocked()))->toBeFalse();
});

it('reports an unexpected failure of one record as a refusal and goes on', function (): void {
    $ids = manyServiceSettings(2);
    $this->actingAs(manyServiceSuperadmin());
    Setting::updating(static function (Setting $setting) use ($ids): void {
        if ($ids[0] === $setting->getKey()) {
            throw new RuntimeException('database exploded');
        }
    });

    $outcomes = manyServiceRun($this, 'update', ['id' => $ids, 'description' => 'many edit']);

    expect(array_column($outcomes, 'status'))->toBe(['refused', 'applied'])
        ->and($outcomes[0]['error'])->toBe('The operation could not be completed.');
});

it('reports no key for a creation that is refused, whatever key its body carried', function (): void {
    $this->actingAs(manyServiceSuperadmin());

    $outcomes = manyServiceRun($this, 'insert', [['id' => 987654, 'name' => 'many_invalid']]);

    expect($outcomes[0]['status'])->toBe('refused')
        ->and($outcomes[0]['id'])->toBeNull();
});
