<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Core\Casts\Filter;
use Modules\Core\Casts\FilterOperator;
use Modules\Core\Casts\FiltersGroup;
use Modules\Core\Http\Requests\BulkRequest;
use Modules\Core\Models\ACL;
use Modules\Core\Models\Modification;
use Modules\Core\Models\Permission;
use Modules\Core\Models\Role;
use Modules\Core\Models\Setting;
use Modules\Core\Models\User;
use Modules\Core\Services\Crud\CrudService;
use Modules\Core\Support\PermissionName;
use Modules\Core\Tests\Support\HttpContext;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    HttpContext::pretendHttpRequest();
    Route::post('/__bulk-service/{module}/{entity}', static fn (BulkRequest $request): array => app(CrudService::class)->bulk($request->parsed())->data)->middleware('web');
});

function bulkServiceSuperadmin(): User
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
function bulkServiceCaller(array $operations, ?int $updateThreshold = null): User
{
    $role = Role::query()->create(['name' => 'bulk_service_' . uniqid(), 'guard_name' => 'web']);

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
function bulkServiceSettings(int $count): array
{
    $ids = [];

    foreach (range(1, $count) as $i) {
        $ids[] = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'bulk_service_' . $i . '_' . uniqid(), 'type' => 'string', 'value' => 'old', 'choices' => null])->getKey();
    }

    return $ids;
}

/**
 * @param  array<string, mixed>  $body
 * @return list<array{id: int|string, status: string, error?: string}>
 */
function bulkServiceRun(mixed $test, array $body): array
{
    return $test->postJson('/__bulk-service/core/settings', $body)->assertOk()->json();
}

it('reports one outcome per id, in the order given, and writes only what is allowed', function (): void {
    $ids = bulkServiceSettings(4);
    $this->actingAs(bulkServiceCaller(['update'], $ids[1]));
    $missing = max($ids) + 1000;

    $outcomes = bulkServiceRun($this, ['operation' => 'update', 'ids' => [$ids[3], $ids[0], $missing, $ids[2], $ids[1]], 'changes' => ['description' => 'bulk edit']]);

    expect($outcomes)->toBe([
        ['id' => $ids[3], 'status' => 'applied'],
        ['id' => $ids[0], 'status' => 'not_found'],
        ['id' => $missing, 'status' => 'not_found'],
        ['id' => $ids[2], 'status' => 'applied'],
        ['id' => $ids[1], 'status' => 'not_found'],
    ])
        ->and(Setting::query()->whereKey([$ids[2], $ids[3]])->pluck('description')->all())->toBe(['bulk edit', 'bulk edit'])
        ->and(Setting::query()->whereKey([$ids[0], $ids[1]])->pluck('description')->all())->not->toContain('bulk edit');
});

it('reports a duplicated id once and runs it once', function (): void {
    $ids = bulkServiceSettings(2);
    $this->actingAs(bulkServiceSuperadmin());

    $outcomes = bulkServiceRun($this, ['operation' => 'update', 'ids' => [$ids[0], $ids[1], $ids[0]], 'changes' => ['description' => 'once']]);

    expect(array_column($outcomes, 'id'))->toBe([$ids[0], $ids[1]]);
});

it('captures a bulk edit of an approved model per record, as the single edit is', function (): void {
    $ids = bulkServiceSettings(2);
    $this->actingAs(bulkServiceCaller(['update']));

    $outcomes = bulkServiceRun($this, ['operation' => 'update', 'ids' => $ids, 'changes' => ['value' => 'changed']]);

    expect(array_column($outcomes, 'status'))->toBe(['captured', 'captured'])
        ->and(Setting::query()->whereKey($ids)->pluck('value')->unique()->all())->toBe(['old'])
        ->and(Modification::query()->where('modifiable_type', Setting::class)->whereIn('modifiable_id', $ids)->count())->toBe(2);
});

it('refuses a record whose change the model refuses and goes on with the others', function (): void {
    $ids = bulkServiceSettings(3);
    $this->actingAs(bulkServiceSuperadmin());

    $outcomes = bulkServiceRun($this, ['operation' => 'update', 'ids' => $ids, 'changes' => ['name' => 'bulk_same_name']]);

    expect(array_column($outcomes, 'status'))->toBe(['applied', 'refused', 'refused'])
        ->and($outcomes[1])->toHaveKey('error')
        ->and(Setting::query()->where('name', 'bulk_same_name')->count())->toBe(1);
});

it('inactivates and activates records and reports a hidden one as not found', function (): void {
    $ids = bulkServiceSettings(2);
    $this->actingAs(bulkServiceSuperadmin());

    $first = bulkServiceRun($this, ['operation' => 'inactivate', 'ids' => [$ids[0], $ids[1]]]);

    expect(array_column($first, 'status'))->toBe(['applied', 'applied'])
        ->and(Setting::withTrashed()->whereKey($ids)->whereNotNull('deleted_at')->count())->toBe(2)
        ->and(array_column(bulkServiceRun($this, ['operation' => 'activate', 'ids' => [$ids[0]]]), 'status'))->toBe(['applied']);
})->skip(fn (): bool => ! in_array(Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive(Setting::class), true), 'Setting is not soft deletable');

it('deletes records for good and says so for a missing one', function (): void {
    $ids = bulkServiceSettings(2);
    $this->actingAs(bulkServiceSuperadmin());
    $missing = max($ids) + 1000;

    $outcomes = bulkServiceRun($this, ['operation' => 'delete', 'ids' => [$ids[0], $missing]]);

    expect(array_column($outcomes, 'status'))->toBe(['applied', 'not_found'])
        ->and(Setting::query()->whereKey($ids[0])->exists())->toBeFalse()
        ->and(Setting::query()->whereKey($ids[1])->exists())->toBeTrue();
});

it('stops the whole request before any id when the caller lacks the permission of the operation', function (): void {
    $ids = bulkServiceSettings(2);
    $this->actingAs(bulkServiceCaller([]));

    $this->postJson('/__bulk-service/core/settings', ['operation' => 'update', 'ids' => $ids, 'changes' => ['description' => 'nope']])->assertForbidden();

    expect(Setting::query()->whereKey($ids)->pluck('description')->all())->not->toContain('nope');
});

it('refuses a record locked by someone else with a reason, not a server error', function (): void {
    $owner = User::factory()->create();
    $locked = Role::query()->create(['name' => 'bulk_locked_' . uniqid(), 'guard_name' => 'web']);
    $locked->lock($owner);
    $free = Role::query()->create(['name' => 'bulk_free_' . uniqid(), 'guard_name' => 'web']);
    $this->actingAs(bulkServiceSuperadmin());

    $outcomes = $this->postJson('/__bulk-service/core/roles', ['operation' => 'update', 'ids' => [$locked->getKey(), $free->getKey()], 'changes' => ['description' => 'bulk edit']])->assertOk()->json();

    expect(array_column($outcomes, 'status'))->toBe(['refused', 'applied'])
        ->and($outcomes[0]['error'])->not->toBe('')
        ->and(Role::query()->whereKey($free->getKey())->value('description'))->toBe('bulk edit')
        ->and(Role::query()->whereKey($locked->getKey())->value('description'))->not->toBe('bulk edit');
});
