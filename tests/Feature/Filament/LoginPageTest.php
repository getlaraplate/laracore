<?php

declare(strict_types=1);

use App\Models\User as AppUser;
use Filament\Facades\Filament;
use Laraplate\Core\Filament\Pages\Login;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Support\LoginAttemptSetting;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

function attemptBackofficeLogin(string $password = 'wrong'): Testable
{
    return Livewire::test(Filament::getPanel('admin')->getLoginRouteAction())
        ->fillForm(['email' => 'operator@example.test', 'password' => $password])
        ->call('authenticate');
}

function expectBackofficeLoginLimit(int $limit): void
{
    for ($number = 1; $number <= $limit; $number++) {
        attemptBackofficeLogin()->assertHasErrors(['data.email'])->assertNotNotified();
    }

    attemptBackofficeLogin('Password1!')->assertHasNoErrors()->assertNotified();
    test()->assertGuest('admin');
}

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $operator = AppUser::query()->findOrFail(User::factory()->create([
        'email' => 'operator@example.test',
        'password' => 'Password1!',
        'email_verified_at' => now(),
    ])->getKey());
    $operator->assignRole(Role::findOrCreate(config()->string('permission.roles.superadmin'), 'web'));
});

it('is the sign in page of the panel', function (): void {
    expect(Filament::getPanel('admin')->getLoginRouteAction())->toBe(Login::class);

    $this->get(route('filament.admin.auth.login'))->assertOk()->assertSeeLivewire(Login::class);
});

it('allows as many attempts a minute as the setting says', function (int $limit): void {
    LoginAttemptSetting::save($limit);

    expectBackofficeLoginLimit($limit);
})->with(['three' => 3, 'seven' => 7]);

it('allows five attempts a minute when there is no setting', function (): void {
    expectBackofficeLoginLimit(5);
});

it('has no limit with 0', function (): void {
    LoginAttemptSetting::save(0);

    for ($number = 1; $number <= 8; $number++) {
        attemptBackofficeLogin()->assertHasErrors(['data.email'])->assertNotNotified();
    }

    attemptBackofficeLogin('Password1!')->assertHasNoErrors();
    $this->assertAuthenticated(Filament::getPanel('admin')->getAuthGuard());
});
