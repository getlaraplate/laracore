<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Laraplate\Core\Filament\Pages\EditProfile;
use Laraplate\Core\Models\User;
use Livewire\Livewire;

it('saves the language and the timezone from the profile page', function (): void {
    config(['app.available_locales' => ['en', 'it']]);
    // Reloaded like the user a real request signs in: the profile form reads every column, not only the factory's.
    $user = User::factory()->create()->refresh();
    $this->actingAs($user, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(EditProfile::class)
        ->fillForm(['lang' => 'it', 'timezone' => 'America/New_York'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($user->refresh()->lang)->toBe('it')
        ->and($user->timezone)->toBe('America/New_York');
});

it('refuses a timezone that is not in the list', function (): void {
    $this->actingAs(User::factory()->create()->refresh(), 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(EditProfile::class)
        ->fillForm(['timezone' => '+02:00'])
        ->call('save')
        ->assertHasFormErrors(['timezone']);
});
