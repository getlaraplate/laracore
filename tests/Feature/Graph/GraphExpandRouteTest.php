<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\CrudApiExposure;

uses(RefreshDatabase::class);

it('registers the api graph expand route under crud', function (): void {
    CrudApiExposure::enable();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/api/v1/crud/graph/expand/Core/users/' . $user->getKey())
        ->assertStatus(403);
});

it('registers the api graph search route under crud', function (): void {
    CrudApiExposure::enable();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/api/v1/crud/graph/search/Core/users?qs=alice')
        ->assertStatus(400);
});

it('registers the api graph stats route under crud', function (): void {
    CrudApiExposure::enable();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/api/v1/crud/graph/stats/Core/users/' . $user->getKey())
        ->assertStatus(403);
});

it('registers the web graph expand route under app crud', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/app/crud/graph/expand/Core/users/' . $user->getKey())
        ->assertStatus(403);
});

it('registers the web graph search route under app crud', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/app/crud/graph/search/Core/users?qs=alice')
        ->assertStatus(400);
});

it('registers the web graph stats route under app crud', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/app/crud/graph/stats/Core/users/' . $user->getKey())
        ->assertStatus(403);
});
