<?php

declare(strict_types=1);

use Illuminate\Support\Js;
use Laraplate\Core\Filament\Plugins\BrowserTimezonePlugin;
use Laraplate\Core\Models\User;

it('renders the script for a user without a timezone', function (): void {
    $this->actingAs(User::factory()->create(['timezone' => null]));

    $html = BrowserTimezonePlugin::make()->render();

    expect($html)->toContain('Intl.DateTimeFormat().resolvedOptions().timeZone')
        ->and($html)->toContain(Js::from(route('core.auth.updatePreferences'))->toHtml());
});

it('renders nothing for a user who already has a timezone', function (): void {
    $this->actingAs(User::factory()->create(['timezone' => 'Europe/Rome']));

    expect(BrowserTimezonePlugin::make()->render())->toBe('');
});

it('renders nothing for a guest', function (): void {
    expect(BrowserTimezonePlugin::make()->render())->toBe('');
});
