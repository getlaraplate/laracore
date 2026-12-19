<?php

declare(strict_types=1);

use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Crud\CrudService;
use Symfony\Component\HttpFoundation\Response;

/**
 * @return array{module: string, entity: string}
 */
function facetsRouteParams(): array
{
    return ['module' => 'core', 'entity' => 'settings'];
}

function seedFacetSettings(): void
{
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'facet_a1_' . uniqid(), 'group_name' => 'A']);
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'facet_a2_' . uniqid(), 'group_name' => 'A']);
    Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'facet_b1_' . uniqid(), 'group_name' => 'B']);
}

it('returns facet counts over the entity via a standalone endpoint', function (): void {
    seedFacetSettings();

    $viewer = User::factory()->create();
    $viewer->assignRole(Role::findOrCreate('superadmin', 'web'));

    $response = $this->actingAs($viewer)->getJson(
        route('core.crud.facets', facetsRouteParams())
            . '?' . http_build_query(['columns' => ['group_name']]),
    );

    $response->assertOk();

    $by_value = collect($response->json('data.group_name'))->keyBy('value');

    expect($by_value['A']['total'])->toBe(2)
        ->and($by_value['A']['count'])->toBe(2)
        ->and($by_value['B']['total'])->toBe(1)
        ->and($by_value['B']['count'])->toBe(1);
});

it('returns a paginated open-facet page when a singular facet payload is sent', function (): void {
    seedFacetSettings();

    $viewer = User::factory()->create();
    $viewer->assignRole(Role::findOrCreate('superadmin', 'web'));

    $response = $this->actingAs($viewer)->getJson(
        route('core.crud.facets', facetsRouteParams())
            . '?' . http_build_query([
                'facet' => ['groupBy' => 'group_name', 'fields' => ['group_name'], 'sort' => 'count_desc'],
            ]),
    );

    $response->assertOk();

    expect($response->json('data.distinctValues'))->toBe(2)
        ->and($response->json('data.values.0.key'))->toBe('A')
        ->and($response->json('data.values.0.total'))->toBe(2)
        ->and($response->json('data.values.0.count'))->toBe(2)
        ->and($response->json('data.values.0.attributes.group_name'))->toBe('A')
        ->and($response->json('data.values.1.key'))->toBe('B');
});

it('denies facets without the select permission on the entity', function (): void {
    $operator = User::factory()->create();

    $response = $this->actingAs($operator)->getJson(
        route('core.crud.facets', facetsRouteParams())
            . '?' . http_build_query(['columns' => ['group_name']]),
    );

    $response->assertStatus(Response::HTTP_FORBIDDEN);
});

it('maps a facet failure onto a client error instead of letting it escape', function (): void {
    seedFacetSettings();

    $viewer = User::factory()->create();
    $viewer->assignRole(Role::findOrCreate('superadmin', 'web'));

    // Facets used to sit outside the shared error mapping, with a `try` that caught only
    // AuthorizationException. Everything else escaped to the global handler as a 500, and the
    // message saying what was wrong with the request never reached the caller.
    $service = Mockery::mock(CrudService::class);
    $service->shouldReceive('facetCounts')->once()->andThrow(new InvalidArgumentException(
        "Facet 'not_a_relation' is not an Eloquent relation on Setting, so it cannot be counted.",
    ));
    app()->instance(CrudService::class, $service);

    $response = $this->actingAs($viewer)->getJson(
        route('core.crud.facets', facetsRouteParams())
            . '?' . http_build_query(['columns' => ['group_name']]),
    );

    $response->assertStatus(Response::HTTP_BAD_REQUEST);

    expect((string) $response->json('error'))->toContain('not_a_relation');
});
