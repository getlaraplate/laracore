<?php

declare(strict_types=1);

use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Laraplate\Core\Filament\Resources\Roles\Pages\EditRole;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Resources\Settings\Pages\EditSetting;
use Laraplate\Core\Filament\Resources\Settings\Pages\ListSettings;
use Laraplate\Core\Filament\Resources\Settings\SettingResource;
use Laraplate\Core\Filament\Resources\Users\Pages\EditUser;
use Laraplate\Core\Filament\Resources\Users\UserResource;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;

beforeEach(function (): void {
    $this->admin = User::factory()->create([
        'email' => 'admin@example.com',
        'password' => 'Aa1!FilamentAdminPass',
    ]);

    $admin_role = Role::factory()->create(['name' => 'admin']);
    $this->admin->roles()->attach($admin_role);
    $this->actingAs($this->admin);
});

it('wires edit pages to their resources', function (): void {
    $role_resource = new ReflectionProperty(EditRole::class, 'resource');
    $setting_resource = new ReflectionProperty(EditSetting::class, 'resource');
    $user_resource = new ReflectionProperty(EditUser::class, 'resource');

    $role_resource->setAccessible(true);
    $setting_resource->setAccessible(true);
    $user_resource->setAccessible(true);

    expect($role_resource->getValue())->toBe(RoleResource::class)
        ->and($setting_resource->getValue())->toBe(SettingResource::class)
        ->and($user_resource->getValue())->toBe(UserResource::class);
});

it('returns the delete, delete for good and restore header actions for edit pages', function (): void {
    $method = new ReflectionMethod(EditRole::class, 'getHeaderActions');
    $method->setAccessible(true);
    $role_actions = $method->invoke(new EditRole);

    $method = new ReflectionMethod(EditUser::class, 'getHeaderActions');
    $method->setAccessible(true);
    $user_actions = $method->invoke(new EditUser());

    $classes = [DeleteAction::class, ForceDeleteAction::class, RestoreAction::class];

    expect(array_map(get_class(...), $role_actions))->toBe($classes)
        ->and(array_map(get_class(...), $user_actions))->toBe($classes);
});

it('returns no tabs for settings list when only one group exists', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create(['group_name' => 'base']);

    $list_settings = new ListSettings();
    $tabs = $list_settings->getTabs();

    expect($tabs)->toBe([]);
});

it('builds tabs and groups when multiple setting groups exist', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create(['group_name' => 'base']);
    Setting::factory()->persistedWithoutApprovalCapture()->create(['group_name' => 'security']);

    $list_settings = new ListSettings();
    $tabs = $list_settings->getTabs();

    $groups_property = new ReflectionProperty(ListSettings::class, 'groups');
    $groups_property->setAccessible(true);
    $groups = $groups_property->getValue($list_settings);

    expect($tabs)->toHaveKeys(['all', 'base', 'security'])
        ->and($groups)->toHaveCount(1);
});
