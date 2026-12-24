<?php

declare(strict_types=1);

use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Filament\Resources\Settings\SettingResource;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Services\ForcedVersionStrategySettings;

uses(RefreshDatabase::class);

it('hides historical settings for models with class-forced DIFF strategy', function (): void {
    $resolver = app(ForcedVersionStrategySettings::class);
    expect($resolver->names())->toContain('versioning.strategy.erp_accounts');

    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'versioning.strategy.erp_accounts', 'value' => 'snapshot',
        'type' => SettingTypeEnum::String, 'group_name' => 'versioning',
        'description' => 'Historical stale setting',
    ]);
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'visible_test_setting', 'value' => 'yes',
        'type' => SettingTypeEnum::String, 'group_name' => 'general',
        'description' => 'Visible setting',
    ]);

    expect(SettingResource::getEloquentQuery()->pluck('name')->all())
        ->toContain('visible_test_setting')
        ->not->toContain('versioning.strategy.erp_accounts')
        ->and(SettingResource::form(Schema::make()))->toBeInstanceOf(Schema::class);
});
