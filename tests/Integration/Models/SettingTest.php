<?php

declare(strict_types=1);

use Illuminate\Validation\Rules\Unique;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Factories\SettingFactory;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Tests\Support\HttpContext;

it('creates setting via factory with default attributes', function (): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'test_setting',
        'type' => SettingTypeEnum::String,
        'group_name' => 'base',
        'encrypted' => false,
    ]);

    expect($setting->exists)->toBeTrue()
        ->and($setting->id)->not->toBeNull()
        ->and($setting->name)->toBe('test_setting')
        ->and($setting->type)->toBe(SettingTypeEnum::String)
        ->and($setting->group_name)->toBe('base')
        ->and($setting->encrypted)->toBeFalse();
});

it('getRules returns rules with default create and update', function (): void {
    $setting = new Setting;

    $rules = $setting->getRules();

    expect($rules)->toHaveKey('create')
        ->and($rules)->toHaveKey('update')
        ->and($rules)->toHaveKey(Setting::DEFAULT_RULE)
        ->and($rules['create']['name'])->toContain('required')
        ->and($rules['update']['name'])->toContain('sometimes');
});

it('type mutator accepts enum', function (): void {
    $setting = new Setting;
    $setting->type = SettingTypeEnum::Boolean;

    expect($setting->type)->toBe(SettingTypeEnum::Boolean);
});

it('type mutator accepts string and maps to enum', function (): void {
    $setting = new Setting;
    $setting->type = 'integer';

    expect($setting->type)->toBe(SettingTypeEnum::Integer);
});

it('type mutator falls back to string for invalid value', function (): void {
    $setting = new Setting;
    $setting->type = 'invalid_type';

    expect($setting->type)->toBe(SettingTypeEnum::String);
});

it('requiresApprovalWhen returns true when fillable except description is modified', function (): void {
    HttpContext::pretendHttpRequest();
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'foo']);

    $method = new ReflectionMethod(Setting::class, 'requiresApprovalWhen');

    $result = $method->invoke($setting, ['name' => 'bar']);
    expect($result)->toBeTrue();
});

it('requiresApprovalWhen returns false when only description is modified', function (): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'foo']);

    $method = new ReflectionMethod(Setting::class, 'requiresApprovalWhen');

    $result = $method->invoke($setting, ['description' => 'New description']);
    expect($result)->toBeFalse();
});

it('requiresApprovalWhen returns false when only group_name and description are modified', function (): void {
    HttpContext::pretendHttpRequest();
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'foo']);

    $method = new ReflectionMethod(Setting::class, 'requiresApprovalWhen');

    expect($method->invoke($setting, ['group_name' => 'other', 'description' => 'New description']))->toBeFalse()
        ->and($method->invoke($setting, ['group_name' => 'other', 'value' => 'changed']))->toBeTrue();
});

it('getRules create rule contains unique constraint closure', function (): void {
    $setting = new Setting;
    $rules = $setting->getRules();

    $create_name_rules = $rules['create']['name'];
    $has_unique = false;

    foreach ($create_name_rules as $rule) {
        if ($rule instanceof Unique) {
            $has_unique = true;
        }
    }

    expect($has_unique)->toBeTrue();
});

it('getRules update rule contains unique constraint with ignore', function (): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create();
    $rules = $setting->getRules();

    $update_name_rules = $rules['update']['name'];
    $has_unique = false;

    foreach ($update_name_rules as $rule) {
        if ($rule instanceof Unique) {
            $has_unique = true;
        }
    }

    expect($has_unique)->toBeTrue();
});

it('casts returns expected keys', function (): void {
    $setting = new Setting;
    $casts = (new ReflectionMethod(Setting::class, 'casts'))->invoke($setting);

    expect($casts)->toHaveKey('value')
        ->and($casts)->toHaveKey('encrypted')
        ->and($casts)->toHaveKey('choices')
        ->and($casts)->toHaveKey('type')
        ->and($casts['type'])->toBe(SettingTypeEnum::class);
});

it('newFactory returns SettingFactory instance', function (): void {
    $method = new ReflectionMethod(Setting::class, 'newFactory');
    $factory = $method->invoke(null);

    expect($factory)->toBeInstanceOf(SettingFactory::class);
});

it('getRules unique name callbacks apply deleted_at scope on create and update', function (): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create();
    $rules = $setting->getRules();

    expect_unique_rules_apply_deleted_at_scope((new Setting)->getRules()['create']['name']);
    expect_unique_rules_apply_deleted_at_scope($rules['update']['name']);
});
