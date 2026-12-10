<?php

declare(strict_types=1);

use Modules\Core\Enums\VersionStrategy;
use Modules\Core\Models\Role;
use Modules\Core\Models\Setting;
use Modules\Core\Models\User;
use Modules\Core\Models\Version;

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

    $limited = $this->getJson($url . '?' . http_build_query(['id' => $user->id, 'limit' => 4]));

    expect($limited->json('data.history'))->toHaveCount(4);
});
