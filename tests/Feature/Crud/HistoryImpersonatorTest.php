<?php

declare(strict_types=1);

use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Support\CrudApiExposure;
use Laraplate\Core\Versioning\VersionStrategyCache;

beforeEach(function (): void {
    CrudApiExposure::enable();
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'versioning.strategy.' . (new User)->getTable(),
        'type' => 'json',
        'value' => VersionStrategy::DIFF->value,
        'choices' => [false, ...VersionStrategy::cases()],
        'group_name' => 'versioning',
    ]);
    app(PerModelSettingResolver::class)->flush();
    VersionStrategyCache::flush();
});

afterEach(function (): void {
    VersionStrategyCache::flush();
});

it('carries the effective user and the impersonator in each history entry', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(Role::findOrCreate('superadmin', 'web'));
    $editor = User::factory()->create();
    $editor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $record = User::factory()->create(['name' => 'Before']);

    $this->actingAs($admin);
    $admin->impersonate($editor);
    $record->update(['name' => 'After']);

    $response = $this->getJson(route('core.api.history', ['module' => 'core', 'entity' => 'users', 'id' => $record->id]));

    $response->assertStatus(200);
    $entries = collect($response->json('data.history'));
    $latest = $entries->first();

    expect($latest)->toHaveKeys(['user_id', 'impersonator_id'])
        ->and($latest['user_id'])->toBe($editor->getKey())
        ->and($latest['impersonator_id'])->toBe($admin->getKey());
});

it('carries a null impersonator when nobody impersonates', function (): void {
    $editor = User::factory()->create();
    $editor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $record = User::factory()->create(['name' => 'Before']);

    $this->actingAs($editor);
    $record->update(['name' => 'After']);

    $response = $this->getJson(route('core.api.history', ['module' => 'core', 'entity' => 'users', 'id' => $record->id]));

    $latest = collect($response->json('data.history'))->first();

    expect($latest['user_id'])->toBe($editor->getKey())
        ->and($latest['impersonator_id'])->toBeNull();
});
