<?php

declare(strict_types=1);

use Modules\Core\Models\Role;
use Modules\Core\Models\Setting;
use Modules\Core\Models\User;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->actor = User::factory()->create();
    $this->actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($this->actor);
});

it('answers one outcome per id on the bulk route', function (): void {
    $ids = [];

    foreach (range(1, 2) as $i) {
        $ids[] = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'bulk_route_' . $i . '_' . uniqid(), 'type' => 'string', 'value' => 'old', 'choices' => null])->getKey();
    }

    $missing = max($ids) + 1000;
    $response = $this->postJson(route('core.crud.bulk', ['module' => 'core', 'entity' => 'settings']), [
        'operation' => 'update',
        'ids' => [...$ids, $missing],
        'changes' => ['description' => 'bulk route'],
    ]);

    $response->assertOk();
    expect($response->json('data'))->toBe([
        ['id' => $ids[0], 'status' => 'applied'],
        ['id' => $ids[1], 'status' => 'applied'],
        ['id' => $missing, 'status' => 'not_found'],
    ])->and(Setting::query()->whereKey($ids)->pluck('description')->unique()->all())->toBe(['bulk route']);
});

it('refuses a bulk request above the configured cap before touching any record', function (): void {
    config()->set('core.crud.bulk_max_ids', 2);
    $ids = User::factory()->count(3)->create()->pluck('id')->all();

    $this->postJson(route('core.crud.bulk', ['module' => 'core', 'entity' => 'users']), ['operation' => 'delete', 'ids' => $ids])
        ->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);

    expect(User::query()->whereKey($ids)->count())->toBe(3);
});

it('refuses the whole request when the caller may not do the operation on the entity', function (): void {
    $this->actingAs(User::factory()->create());

    $this->postJson(route('core.crud.bulk', ['module' => 'core', 'entity' => 'users']), ['operation' => 'delete', 'ids' => [1]])
        ->assertStatus(Response::HTTP_FORBIDDEN);
});

it('does not serve an entity the CRUD API does not expose', function (): void {
    $this->postJson(route('core.crud.bulk', ['module' => 'core', 'entity' => 'versions']), ['operation' => 'delete', 'ids' => [1]])
        ->assertStatus(Response::HTTP_NOT_FOUND);
});

it('mounts the route on the app and api surfaces', function (string $name, string $uri): void {
    $route = app('router')->getRoutes()->getByName($name);

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe($uri)
        ->and($route->methods())->toContain('POST');
})->with([
    'app' => ['core.crud.bulk', 'app/crud/bulk/{module}/{entity}'],
    'api' => ['core.api.bulk', 'api/v1/bulk/{module}/{entity}'],
]);

it('is not served on the api surface while the CRUD API is not exposed', function (): void {
    config()->set('core.expose_api', false);

    $this->postJson(route('core.api.bulk', ['module' => 'core', 'entity' => 'users']), ['operation' => 'delete', 'ids' => [1]])
        ->assertStatus(Response::HTTP_FORBIDDEN);
});
