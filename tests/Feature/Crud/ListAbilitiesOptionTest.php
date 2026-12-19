<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Laraplate\Core\Http\Requests\ListRequest;
use Laraplate\Core\Http\Requests\SearchRequest;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;

beforeEach(function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($actor);

    Route::get('/__list-abilities-probe/{module}/{entity}', static fn (ListRequest $request): array => [
        'abilities' => $request->parsed()->abilities,
    ])->middleware('web');
});

/**
 * @param  array<string, mixed>  $query
 */
function listAbilitiesProbeUrl(array $query): string
{
    return '/__list-abilities-probe/core/settings?' . http_build_query($query);
}

it('reads the abilities option as a list of known operations', function (): void {
    $this->getJson(listAbilitiesProbeUrl(['abilities' => ['update', 'delete']]))
        ->assertOk()
        ->assertExactJson(['abilities' => ['update', 'delete']]);
});

it('refuses an unknown operation with a validation error', function (): void {
    $this->getJson(listAbilitiesProbeUrl(['abilities' => ['update', 'approve']]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['abilities.1']);
});

it('leaves abilities empty when the option is absent', function (): void {
    $this->getJson(listAbilitiesProbeUrl([]))
        ->assertOk()
        ->assertExactJson(['abilities' => []]);
});

it('reads a repeated operation once', function (): void {
    $this->getJson(listAbilitiesProbeUrl(['abilities' => ['update', 'update']]))
        ->assertOk()
        ->assertExactJson(['abilities' => ['update']]);
});

it('refuses the option on the routes that return no rows to flag', function (string $route, array $query): void {
    $base = route($route, ['module' => 'core', 'entity' => 'settings']);

    expect($this->getJson($base . '?' . http_build_query($query))->getStatusCode())->toBe(200)
        ->and($this->getJson($base . '?' . http_build_query([...$query, 'abilities' => ['update']]))->getStatusCode())->toBeIn([400, 422]);
})->with([
    'facets' => ['core.crud.facets', []],
    'aggregate' => ['core.crud.aggregate', ['measures' => [['fn' => 'count']]]],
    'freshness' => ['core.crud.freshness', []],
]);

it('still reads the option on the list route', function (): void {
    $url = route('core.crud.list', ['module' => 'core', 'entity' => 'settings']) . '?' . http_build_query(['abilities' => ['update']]);

    $this->getJson($url)->assertOk()->assertJsonPath('meta.abilities', ['update']);
});

it('refuses the option on a search request', function (): void {
    Route::get('/__search-abilities-probe/{module}/{entity}', static fn (SearchRequest $request): array => ['ok' => true])->middleware('web');
    $url = '/__search-abilities-probe/core/settings?' . http_build_query(['qs' => 'needle']);

    $this->getJson($url)->assertOk();
    $this->getJson($url . '&' . http_build_query(['abilities' => ['update']]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['abilities']);
});
