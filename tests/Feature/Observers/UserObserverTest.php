<?php

declare(strict_types=1);

use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Observers\UserObserver;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Versioning\VersionStrategyCache;

it('created sends verification email when config enabled and user unverified', function (): void {
    Notification::fake();
    config()->set('core.auth.email_verification.enabled', true);

    $user = User::factory()->create(['email_verified_at' => null]);

    Notification::assertSentTo($user, VerifyEmail::class);
});

it('created does not send verification email when config disabled', function (): void {
    Notification::fake();
    config()->set('core.auth.email_verification.enabled', false);

    $user = User::factory()->create(['email_verified_at' => null]);

    Notification::assertNothingSent();
});

it('created does not send verification email when user already verified', function (): void {
    Notification::fake();
    config()->set('core.auth.email_verification.enabled', true);

    $user = User::factory()->create(['email_verified_at' => now()]);

    Notification::assertNothingSent();
});

it('deleted observer clears license_id when licenses enabled', function (): void {
    config()->set('core.auth.licenses.enabled', true);

    $license = License::factory()->create();
    $user = User::factory()->create(['license_id' => $license->id]);

    $observer = new UserObserver;

    User::withoutEvents(function () use ($observer, $user): void {
        $observer->deleted($user);
    });

    expect($user->license_id)->toBeNull();
});

it('deleted observer skips when licenses disabled', function (): void {
    config()->set('core.auth.licenses.enabled', false);

    $license = License::factory()->create();
    $user = User::factory()->create(['license_id' => $license->id]);

    $observer = new UserObserver;
    $observer->deleted($user);

    expect($user->license_id)->toBe($license->id);
});

it('fills username from the name of a new user', function (): void {
    $user = User::factory()->create(['name' => 'José Núñez', 'username' => null]);

    expect($user->username)->toBe('jose-nunez')
        ->and($user->fresh()?->username)->toBe('jose-nunez');
});

it('suffixes the id when the name is taken', function (): void {
    User::factory()->create(['name' => 'Someone', 'username' => 'Anna-Rossi']);

    $user = User::factory()->create(['name' => 'Anna Rossi', 'username' => null]);

    expect($user->username)->toBe('anna-rossi-' . $user->getKey())
        ->and($user->fresh()?->username)->toBe('anna-rossi-' . $user->getKey());
});

it('uses user-id when the name holds an email', function (): void {
    $user = User::factory()->create(['name' => 'mario.rossi@example.com', 'username' => null]);

    expect($user->fresh()?->username)->toBe('user-' . $user->getKey());
});

it('keeps a username given explicitly', function (): void {
    $user = User::factory()->create(['name' => 'Anna Rossi', 'username' => 'chosen.handle']);

    expect($user->fresh()?->username)->toBe('chosen.handle');
});

it('never derives username from the email', function (): void {
    // An application installed into may keep users.name nullable; Laraplate's own table does not.
    Schema::table(CoreTables::Users->value, static function (Blueprint $table): void {
        $table->string('name')->nullable()->change();
    });

    $user = new User(['email' => 'mario.rossi@example.com', 'password' => 'secret']);
    $user->setSkipValidation();
    $user->save();

    expect($user->fresh()?->username)->toBe('user-' . $user->getKey())
        ->and(User::query()->withoutGlobalScopes()->pluck('username')->filter(static fn (?string $username): bool => str_contains((string) $username, 'mario'))->all())->toBe([]);
});

it('sends the verification email once when the username is filled after the insert', function (): void {
    Notification::fake();
    config()->set('core.auth.email_verification.enabled', true);

    $user = User::factory()->create(['name' => 'Anna Rossi', 'username' => null, 'email_verified_at' => null]);

    Notification::assertSentToTimes($user, VerifyEmail::class, 1);
    expect($user->fresh()?->username)->toBe('anna-rossi');
});

it('keeps the placeholder out of the version history of a new user', function (): void {
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'versioning.strategy.' . (new User)->getTable(),
        'type' => 'json',
        'value' => VersionStrategy::DIFF->value,
        'choices' => [false, ...VersionStrategy::cases()],
        'group_name' => 'versioning',
    ]);
    app(PerModelSettingResolver::class)->flush();
    VersionStrategyCache::flush();

    try {
        User::factory()->create(['name' => 'Anna Rossi', 'username' => 'anna-rossi']);
        $user = User::factory()->create(['name' => 'Anna Rossi', 'username' => null]);

        $versions = $user->versions()->get();
        $stored = $versions->map(static fn (Version $version): string => (string) json_encode([$version->getAttribute('contents'), $version->getAttribute('original_contents')]))->implode(' ');

        expect($versions)->not->toBeEmpty()
            ->and($stored)->not->toContain('pending-')
            ->and($stored)->toContain('anna-rossi-' . $user->getKey());
    } finally {
        VersionStrategyCache::flush();
    }
});

it('writes only the username when it replaces the placeholder', function (): void {
    User::factory()->create(['name' => 'Anna Rossi', 'username' => 'anna-rossi']);
    $changes = null;
    User::saved(static function (User $user) use (&$changes): void {
        $changes = $user->getChanges();
    });
    DB::enableQueryLog();

    $user = User::factory()->create(['name' => 'Anna Rossi', 'username' => null]);

    $updates = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(static fn (string $query): bool => str_starts_with(mb_strtolower($query), 'update "users"'))
        ->values()
        ->all();

    expect($updates)->toBe(['update "users" set "username" = ? where "users"."id" = ?'])
        ->and(array_diff(array_keys($changes ?? []), ['username']))->toBe([])
        ->and($user->isDirty())->toBeFalse()
        ->and($user->username)->toBe('anna-rossi-' . $user->getKey())
        ->and($user->fresh()?->username)->toBe('anna-rossi-' . $user->getKey());
});

it('takes the placeholder when a user created meanwhile took the free name it derived', function (): void {
    // The other user commits between the check and the insert: after the model's validation, before its insert.
    User::creating(static function (User $user): void {
        if ($user->username === 'anna-rossi') {
            DB::table(CoreTables::Users->value)->insert([
                'name' => 'Racer',
                'email' => 'racer@example.test',
                'password' => 'secret',
                'username' => 'anna-rossi',
            ]);
        }
    });

    $creating = 0;
    User::creating(static function () use (&$creating): void {
        $creating++;
    });

    $user = User::factory()->create(['name' => 'Anna Rossi', 'username' => null]);

    // Only the insert is retried: the creating listeners, the model's validation among them, ran once.
    expect($user->username)->toBe('anna-rossi-' . $user->getKey())
        ->and($user->fresh()?->username)->toBe('anna-rossi-' . $user->getKey())
        ->and(User::query()->withoutGlobalScopes()->where('username', 'anna-rossi')->value('name'))->toBe('Racer')
        ->and($creating)->toBe(1);
});

it('does not retry a unique violation a created listener throws after the insert', function (): void {
    $creating = 0;
    User::creating(static function () use (&$creating): void {
        $creating++;
    });
    User::created(static function (User $user): void {
        // A listener that writes a second row with the same email, after the user's own row was inserted.
        DB::table(CoreTables::Users->value)->insert([
            'name' => 'Duplicate',
            'email' => $user->email,
            'password' => 'secret',
            'username' => 'duplicate',
        ]);
    });

    expect(fn () => User::factory()->create(['name' => 'Anna Rossi', 'username' => null, 'email' => 'anna@example.test']))
        ->toThrow(UniqueConstraintViolationException::class, 'users.email')
        ->and($creating)->toBe(1)
        ->and(User::query()->withoutGlobalScopes()->where('email', 'anna@example.test')->pluck('username')->all())->toBe(['anna-rossi']);
});

it('keeps an explicit username that clashes at the insert as the failure it is', function (): void {
    User::creating(static function (User $user): void {
        if ($user->username === 'chosen.handle') {
            DB::table(CoreTables::Users->value)->insert([
                'name' => 'Racer',
                'email' => 'racer@example.test',
                'password' => 'secret',
                'username' => 'chosen.handle',
            ]);
        }
    });

    expect(fn () => User::factory()->create(['name' => 'Anna Rossi', 'username' => 'chosen.handle']))
        ->toThrow(UniqueConstraintViolationException::class);
});
