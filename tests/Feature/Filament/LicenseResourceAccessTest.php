<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laraplate\Core\Filament\Resources\Licenses\LicenseResource;
use Laraplate\Core\Filament\Resources\Licenses\Pages\ListLicenses;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    if (! class_exists(App\Models\User::class)) {
        class_alias(User::class, App\Models\User::class);
    }

    /** @var App\Models\User $actor */
    $actor = App\Models\User::query()->create(User::factory()->raw());
    $actor->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));

    $this->actingAs($actor);
    Filament::setCurrentPanel('admin');
});

it('hides the licenses resource when user licenses are disabled', function (): void {
    config(['core.auth.licenses.enabled' => false]);

    expect(LicenseResource::canAccess())->toBeFalse();

    Livewire::test(ListLicenses::class)->assertForbidden();
});

it('shows the licenses resource when user licenses are enabled', function (): void {
    config(['core.auth.licenses.enabled' => true]);

    expect(LicenseResource::canAccess())->toBeTrue();

    Livewire::test(ListLicenses::class)->assertOk();
});
