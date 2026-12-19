<?php

declare(strict_types=1);

use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\PerModelSettingResolver;

beforeEach(function (): void {
    app(PerModelSettingResolver::class)->flush();
});

it('soft deletes by default when no setting is defined', function (): void {
    $user = User::factory()->create();
    $id = $user->id;
    $user->delete();

    expect(User::query()->find($id))->toBeNull();
    expect(User::query()->withTrashed()->find($id))->not->toBeNull();
    expect(User::query()->withTrashed()->find($id)?->trashed())->toBeTrue();
});

it('performs hard delete when soft_deletes setting is disabled for the model table', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'soft_deletes.enabled.users',
        'group_name' => 'soft_deletes',
        'type' => SettingTypeEnum::Boolean,
        'value' => false,
    ]);

    app(PerModelSettingResolver::class)->flush();

    $user = User::factory()->create();
    $id = $user->id;
    $user->delete();

    expect(User::query()->withTrashed()->find($id))->toBeNull();
});

it('returns false from restore when soft deletes persistence is disabled', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'soft_deletes.enabled.users',
        'group_name' => 'soft_deletes',
        'type' => SettingTypeEnum::Boolean,
        'value' => false,
    ]);

    app(PerModelSettingResolver::class)->flush();

    $user = User::factory()->create();

    expect($user->restore())->toBeFalse();
});
