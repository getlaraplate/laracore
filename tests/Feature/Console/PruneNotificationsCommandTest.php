<?php

declare(strict_types=1);

use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laraplate\Core\Models\User;

function notificationFor(User $user, ?DateTimeInterface $read_at): DatabaseNotification
{
    return DatabaseNotification::query()->forceCreate([
        'id' => (string) Str::uuid(),
        'type' => 'test',
        'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->getKey(),
        'data' => '{}',
        'read_at' => $read_at,
    ]);
}

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-10 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('deletes old read notifications and keeps unread and recent ones', function (): void {
    $user = User::factory()->create();
    $old = notificationFor($user, now()->subDays(100));
    $unread = notificationFor($user, null);
    $recent = notificationFor($user, now()->subDays(10));

    $this->artisan('notifications:prune')->assertSuccessful();

    expect(DatabaseNotification::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(DatabaseNotification::query()->whereKey($unread->id)->exists())->toBeTrue()
        ->and(DatabaseNotification::query()->whereKey($recent->id)->exists())->toBeTrue();
});

it('deletes across more than one chunk', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 1005) as $_) {
        notificationFor($user, now()->subDays(100));
    }

    $this->artisan('notifications:prune')->assertSuccessful();

    expect(DatabaseNotification::query()->count())->toBe(0);
});

it('keeps everything when the retention window is not positive', function (): void {
    config()->set('core.notifications.retention_days', 0);
    notificationFor(User::factory()->create(), now()->subDays(400));

    $this->artisan('notifications:prune')->assertSuccessful();

    expect(DatabaseNotification::query()->count())->toBe(1);
});
