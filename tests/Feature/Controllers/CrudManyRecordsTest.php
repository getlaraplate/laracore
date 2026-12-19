<?php

declare(strict_types=1);

use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = User::factory()->create();
    $this->actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($this->actor);
});

/**
 * @return list<int>
 */
function manyRouteSettings(int $count): array
{
    $ids = [];

    foreach (range(1, $count) as $i) {
        $ids[] = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'many_route_' . $i . '_' . uniqid(), 'type' => 'string', 'value' => 'old', 'choices' => null])->getKey();
    }

    return $ids;
}

function manyRoute(string $name, string $entity = 'settings'): string
{
    return route($name, ['module' => 'core', 'entity' => $entity]);
}

it('answers one outcome per record on update, in both forms', function (): void {
    $ids = manyRouteSettings(3);
    $missing = max($ids) + 1000;

    $list = $this->patchJson(manyRoute('core.crud.replace'), [['id' => $ids[0], 'description' => 'first'], ['id' => $missing, 'description' => 'gone']]);
    $patch = $this->patchJson(manyRoute('core.crud.replace'), ['id' => [$ids[1], $ids[2]], 'description' => 'shared']);

    expect($list->assertOk()->json('data'))->toBe([
        ['index' => 0, 'id' => $ids[0], 'status' => 'applied'],
        ['index' => 1, 'id' => $missing, 'status' => 'not_found'],
    ])
        ->and($patch->assertOk()->json('data'))->toBe([
            ['index' => 0, 'id' => $ids[1], 'status' => 'applied'],
            ['index' => 1, 'id' => $ids[2], 'status' => 'applied'],
        ])
        ->and(Setting::query()->whereKey($ids[0])->value('description'))->toBe('first')
        ->and(Setting::query()->whereKey([$ids[1], $ids[2]])->pluck('description')->unique()->all())->toBe(['shared']);
});

it('answers a single update as it always did', function (): void {
    $id = manyRouteSettings(1)[0];

    $response = $this->patchJson(manyRoute('core.crud.replace'), ['id' => $id, 'description' => 'single']);

    $response->assertOk();
    expect($response->json('data.0.description'))->toBe('single')
        ->and($response->json('data.0'))->not->toHaveKey('status');
});

it('deletes many records by a list of keys or a list of bodies, by POST', function (): void {
    $ids = manyRouteSettings(4);

    $patch = $this->postJson(manyRoute('core.crud.delete'), ['id' => [$ids[0], $ids[1]]]);
    $list = $this->postJson(manyRoute('core.crud.delete'), [['id' => $ids[2]], ['id' => $ids[3]]]);

    expect(array_column($patch->assertOk()->json('data'), 'status'))->toBe(['applied', 'applied'])
        ->and(array_column($list->assertOk()->json('data'), 'status'))->toBe(['applied', 'applied'])
        ->and(Setting::query()->whereKey($ids)->count())->toBe(0);
});

it('creates many records from a list of bodies', function (): void {
    $body = static fn (string $name): array => ['name' => $name . uniqid(), 'type' => 'string', 'group_name' => 'many', 'description' => 'd', 'encrypted' => false, 'value' => 'v'];

    $response = $this->postJson(manyRoute('core.crud.insert'), [$body('many_a_'), $body('many_b_')]);

    $outcomes = $response->assertOk()->json('data');
    expect(array_column($outcomes, 'status'))->toBe(['applied', 'applied'])
        ->and(Setting::query()->whereKey(array_column($outcomes, 'id'))->count())->toBe(2);
});

it('inactivates, activates, locks and unlocks a list of keys', function (): void {
    $setting_ids = manyRouteSettings(2);
    $role_ids = [
        (int) Role::query()->create(['name' => 'many_r1_' . uniqid(), 'guard_name' => 'web'])->getKey(),
        (int) Role::query()->create(['name' => 'many_r2_' . uniqid(), 'guard_name' => 'web'])->getKey(),
    ];

    $inactivated = $this->patchJson(manyRoute('core.crud.inactivate'), ['id' => $setting_ids]);
    $activated = $this->patchJson(manyRoute('core.crud.activate'), ['id' => $setting_ids]);
    $locked = $this->patchJson(manyRoute('core.crud.lock', 'roles'), ['id' => $role_ids, 'freeze' => true]);
    $unlocked = $this->patchJson(manyRoute('core.crud.unlock', 'roles'), ['id' => $role_ids]);

    foreach ([$inactivated, $activated, $locked, $unlocked] as $response) {
        expect(array_column($response->assertOk()->json('data'), 'status'))->toBe(['applied', 'applied']);
    }
})->skip(fn (): bool => ! in_array(Illuminate\Database\Eloquent\SoftDeletes::class, class_uses_recursive(Setting::class), true), 'Setting is not soft deletable');

it('refuses an invalid patch once, and writes nothing', function (): void {
    $ids = manyRouteSettings(2);

    $this->patchJson(manyRoute('core.crud.replace'), ['id' => $ids, 'type' => 'not-a-setting-type'])
        ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

    expect(Setting::query()->whereKey($ids)->pluck('type')->map(static fn (BackedEnum $type): string => (string) $type->value)->unique()->all())->toBe(['string']);
});

it('refuses, key by key, a unique value a patch over several keys cannot give to all', function (): void {
    $ids = manyRouteSettings(3);

    $response = $this->patchJson(manyRoute('core.crud.replace'), ['id' => $ids, 'name' => 'many_same_name']);

    $outcomes = $response->assertOk()->json('data');
    expect(array_column($outcomes, 'status'))->toBe(['applied', 'refused', 'refused'])
        ->and($outcomes[1]['error'])->not->toBe('')
        ->and(Setting::query()->where('name', 'many_same_name')->count())->toBe(1);
});

it('keeps the holder of a unique value applied when the first key collides with it', function (): void {
    $ids = manyRouteSettings(3);
    Setting::query()->whereKey($ids[2])->update(['name' => 'many_held_name']);

    $outcomes = $this->patchJson(manyRoute('core.crud.replace'), ['id' => $ids, 'name' => 'many_held_name'])->assertOk()->json('data');

    expect(array_column($outcomes, 'status'))->toBe(['refused', 'refused', 'applied']);
});

it('answers 422 above the cap and for the same record twice, and writes nothing', function (): void {
    config()->set('core.crud.bulk_max_ids', 2);
    $ids = manyRouteSettings(3);

    $this->postJson(manyRoute('core.crud.delete'), ['id' => $ids])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    $this->postJson(manyRoute('core.crud.delete'), [['id' => $ids[0]], ['id' => $ids[0]]])->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

    expect(Setting::query()->whereKey($ids)->count())->toBe(3);
});

it('refuses the whole request when the caller may not write the entity', function (): void {
    $ids = manyRouteSettings(2);
    $this->actingAs(User::factory()->create());

    $this->patchJson(manyRoute('core.crud.replace'), ['id' => $ids, 'description' => 'nope'])->assertStatus(Response::HTTP_FORBIDDEN);

    expect(Setting::query()->whereKey($ids)->pluck('description')->all())->not->toContain('nope');
});

it('takes the same bodies on the api surface, behind the api switch', function (): void {
    $ids = manyRouteSettings(2);
    config()->set('core.expose_api', true);

    $this->patchJson(route('core.api.replace', ['module' => 'core', 'entity' => 'settings']), ['id' => $ids, 'description' => 'api'])
        ->assertOk();

    expect(Setting::query()->whereKey($ids)->pluck('description')->unique()->all())->toBe(['api']);

    config()->set('core.expose_api', false);

    $this->patchJson(route('core.api.replace', ['module' => 'core', 'entity' => 'settings']), ['id' => $ids, 'description' => 'off'])
        ->assertStatus(Response::HTTP_FORBIDDEN);
});

it('does not serve an entity the CRUD API does not expose, whatever the body', function (): void {
    $this->postJson(manyRoute('core.crud.delete', 'versions'), ['id' => [1, 2]])->assertStatus(Response::HTTP_NOT_FOUND);
    $this->postJson(manyRoute('core.crud.delete', 'versions'), [['id' => 1]])->assertStatus(Response::HTTP_NOT_FOUND);
});

it('does not fail a whole patch for what the first record alone makes of it', function (): void {
    $integer = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'many_int_' . uniqid(), 'type' => 'integer', 'value' => '1', 'choices' => null])->getKey();
    $string = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'many_str_' . uniqid(), 'type' => 'string', 'value' => 'old', 'choices' => null])->getKey();

    foreach ([[$integer, $string], [$string, $integer]] as $ids) {
        $outcomes = $this->patchJson(manyRoute('core.crud.replace'), ['id' => $ids, 'value' => 'abc'])->assertOk()->json('data');

        $statuses = array_column($outcomes, 'status', 'id');
        expect($statuses[$string])->toBe('applied')
            ->and($statuses[$integer])->toBe('refused');

        Setting::query()->whereKey($string)->update(['value' => 'old']);
    }
});
