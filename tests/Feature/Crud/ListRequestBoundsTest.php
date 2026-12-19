<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;

beforeEach(function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($actor);
});

/**
 * @param  array<string, mixed>  $query
 */
function listRequestBoundsUrl(array $query): string
{
    return route('core.crud.list', ['module' => 'core', 'entity' => 'settings']) . '?' . http_build_query($query);
}

it('ships the documented defaults of the read caps', function (): void {
    expect(config('core.crud.max_page_size'))->toBe(500)
        ->and(config('core.crud.max_history'))->toBe(200)
        ->and(config('core.crud.max_facet_rows'))->toBe(5000);
});

it('refuses a page size above the cap', function (): void {
    $this->getJson(listRequestBoundsUrl(['page' => 1, 'pagination' => 100000]))
        ->assertUnprocessable();
});

it('refuses a limit above the cap', function (): void {
    $this->getJson(listRequestBoundsUrl(['limit' => 100000]))->assertUnprocessable();
});

it('refuses from without to', function (): void {
    $this->getJson(listRequestBoundsUrl(['from' => 1]))->assertUnprocessable();
});

it('refuses a to below from', function (): void {
    $this->getJson(listRequestBoundsUrl(['from' => 10, 'to' => 5]))->assertUnprocessable();
});

it('refuses a from-to range wider than the cap', function (): void {
    $this->getJson(listRequestBoundsUrl(['from' => 1, 'to' => 1000]))->assertUnprocessable();
});

it('answers a from-to range that fills the cap exactly', function (): void {
    config()->set('core.crud.max_page_size', 5);

    foreach (range(1, 8) as $i) {
        Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'bounds_range_' . $i . '_' . uniqid()]);
    }

    $response = $this->getJson(listRequestBoundsUrl(['from' => 1, 'to' => 5]));

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(5);

    $this->getJson(listRequestBoundsUrl(['from' => 1, 'to' => 6]))->assertUnprocessable();
});

it('caps the history of a record when no limit is asked', function (): void {
    config()->set('core.crud.max_history', 3);

    $user = User::factory()->create(['name' => 'History capped']);
    $versioned = User::query()->withoutGlobalScopes()->findOrFail($user->getKey());
    $versioned->versionStrategy = VersionStrategy::SNAPSHOT;

    foreach (range(1, 5) as $ignored) {
        Version::createForModel($versioned, [], null, VersionStrategy::SNAPSHOT);
    }

    $url = route('core.crud.history', ['module' => 'core', 'entity' => 'users']);

    $response = $this->getJson($url . '?' . http_build_query(['id' => $user->id]));

    $response->assertOk();
    expect($response->json('data.history'))->toHaveCount(3);

    $limited = $this->getJson($url . '?' . http_build_query(['id' => $user->id, 'limit' => 2]));

    expect($limited->json('data.history'))->toHaveCount(2);
});

it('refuses an explicit history limit above the cap', function (): void {
    config()->set('core.crud.max_history', 3);

    $user = User::factory()->create();

    $this->getJson(route('core.crud.history', ['module' => 'core', 'entity' => 'users']) . '?' . http_build_query(['id' => $user->id, 'limit' => 4]))
        ->assertUnprocessable();
});

it('cuts a tree read without a key at the cap, in key order, and says so', function (): void {
    config()->set('core.crud.max_page_size', 2);

    foreach (['a', 'b', 'c'] as $suffix) {
        Role::factory()->create(['name' => 'bounds_tree_' . $suffix . '_' . uniqid(), 'guard_name' => 'web']);
    }

    $response = $this->json('GET', route('core.crud.tree', ['module' => 'core', 'entity' => 'roles']), ['children' => true]);

    $response->assertOk();

    $ids = collect($response->json('data'))->pluck('id')->all();
    $sorted = $ids;
    sort($sorted);

    expect($ids)->toHaveCount(2)
        ->and($ids)->toBe($sorted)
        ->and($response->json('meta.truncated'))->toBeTrue();
});

it('does not flag a tree read that fits the cap as truncated', function (): void {
    config()->set('core.crud.max_page_size', 500);

    $response = $this->json('GET', route('core.crud.tree', ['module' => 'core', 'entity' => 'roles']), ['children' => true]);

    $response->assertOk();
    expect($response->json('meta.truncated'))->toBeFalse();
});

it('refuses a sort on a property the entity does not have instead of failing in the database', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'sort_unknown_' . uniqid()]);

    $response = $this->getJson(listRequestBoundsUrl(['sort' => [['property' => 'not_a_column', 'direction' => 'asc']]]));

    $response->assertStatus(400);
    expect((string) $response->json('error'))->toContain('not_a_column');
});

it('still sorts by a real column', function (): void {
    foreach (['sort_b_', 'sort_a_'] as $prefix) {
        Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => $prefix . uniqid()]);
    }

    $response = $this->getJson(listRequestBoundsUrl(['sort' => [['property' => 'name', 'direction' => 'desc']], 'pagination' => 100]));

    $response->assertOk();
    $names = collect($response->json('data'))->pluck('name')->all();

    expect($names)->toBe(collect($names)->sortDesc()->values()->all())
        ->and(count($names))->toBeGreaterThanOrEqual(2);
});

it('ends the order of a list with the primary key, so that equal sort values never make a page repeat or skip a row', function (): void {
    DB::enableQueryLog();

    $this->getJson(listRequestBoundsUrl(['sort' => [['property' => 'group_name', 'direction' => 'asc']], 'pagination' => 2, 'page' => 1]))->assertOk();

    $list_queries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(static fn (string $sql): bool => str_contains($sql, 'from "core_settings"') && str_contains($sql, ' limit '))
        ->values();

    expect($list_queries)->not->toBeEmpty()
        ->and($list_queries->first())->toMatch('/order by "(core_settings"\."|)group_name" asc, "core_settings"\."id" asc/');
});

it('orders an unsorted list by the primary key', function (): void {
    DB::enableQueryLog();

    $this->getJson(listRequestBoundsUrl(['pagination' => 2, 'page' => 1]))->assertOk();

    $list_queries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(static fn (string $sql): bool => str_contains($sql, 'from "core_settings"') && str_contains($sql, ' limit '))
        ->values();

    expect($list_queries->first())->toContain('order by "core_settings"."id" asc');
});
