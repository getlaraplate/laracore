<?php

declare(strict_types=1);

use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;

/**
 * `CrudService::update()`, `delete()` and lock/unlock iterate their matches with `lazy(100)`, which
 * pages with OFFSET over a query the loop itself changes. That is safe only because a write names
 * exactly one record by its whole primary key. A list of keys keeps that true: each key is written
 * by its own single write, so these tests hold that every record of a list is written once, and
 * once only, whatever the size of the list.
 */
beforeEach(function (): void {
    $this->actor = User::factory()->create();
    $this->actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($this->actor);
});

it('writes each key of a list once, and only the keys of the list', function (): void {
    $users = User::factory()->count(3)->create();
    $bystander = User::factory()->create(['name' => 'bystander']);
    $ids = $users->pluck('id')->all();
    $writes = [];
    User::updating(static function (User $user) use (&$writes): void {
        $writes[] = $user->getKey();
    });

    $this->patchJson(route('core.crud.replace', ['module' => 'core', 'entity' => 'users']), ['id' => $ids, 'name' => 'renamed'])->assertOk();

    sort($writes);
    $expected = $ids;
    sort($expected);

    expect(array_values(array_diff($writes, [$bystander->getKey()])))->toBe($expected)
        ->and(User::query()->whereKey($ids)->pluck('name')->unique()->all())->toBe(['renamed'])
        ->and(User::query()->whereKey($bystander->getKey())->value('name'))->toBe('bystander');
});

it('deletes each key of a list, and only those', function (): void {
    $ids = User::factory()->count(3)->create()->pluck('id')->all();
    $bystander = User::factory()->create();

    $this->postJson(route('core.crud.delete', ['module' => 'core', 'entity' => 'users']), ['id' => $ids])->assertOk();

    expect(User::withTrashed()->whereKey($ids)->count())->toBe(0)
        ->and(User::query()->whereKey($bystander->getKey())->exists())->toBeTrue();
});

it('locks each key of a list, and only those', function (): void {
    $roles = collect(range(1, 3))->map(static fn (int $i): Role => Role::query()->create(['name' => 'paging_lock_' . $i . '_' . uniqid(), 'guard_name' => 'web']));
    $bystander = Role::query()->create(['name' => 'paging_bystander_' . uniqid(), 'guard_name' => 'web']);
    $ids = $roles->pluck('id')->all();

    $this->patchJson(route('core.crud.lock', ['module' => 'core', 'entity' => 'roles']), ['id' => $ids, 'freeze' => true])->assertOk();

    expect(Role::query()->whereKey($ids)->get()->every(static fn (Role $role): bool => $role->isLocked()))->toBeTrue()
        ->and(Role::query()->whereKey($bystander->getKey())->first()?->isLocked())->toBeFalse();
});
