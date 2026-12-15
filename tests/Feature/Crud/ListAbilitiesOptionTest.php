<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Requests\ListRequest;
use Modules\Core\Models\Role;
use Modules\Core\Models\User;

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
