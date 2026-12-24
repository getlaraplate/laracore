<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laraplate\Core\Models\User;
use Laraplate\Core\Versioning\VersionActorResolver;

/**
 * The username of the system service account, the way the application configures it.
 */
function systemAccountUsername(): string
{
    $username = config('permission.users.system');

    return is_string($username) && $username !== '' ? $username : 'system';
}

function removeSystemAccount(): void
{
    User::query()->withoutGlobalScopes()->where('username', systemAccountUsername())->forceDelete();
}

function createSystemAccount(): User
{
    removeSystemAccount();

    return User::factory()->create(['username' => systemAccountUsername()]);
}

function freshVersionActorResolver(): VersionActorResolver
{
    app()->forgetInstance(VersionActorResolver::class);

    return resolve(VersionActorResolver::class);
}

it('prefers the explicit actor over the signed-in user', function (): void {
    $session_user = User::factory()->create();
    $explicit = User::factory()->create();
    $this->actingAs($session_user);

    expect(freshVersionActorResolver()->resolve($explicit))->toBe($explicit->getKey())
        ->and(freshVersionActorResolver()->resolve($explicit->getKey()))->toBe($explicit->getKey());
});

it('uses the signed-in user when no actor is declared', function (): void {
    $session_user = User::factory()->create();
    createSystemAccount();
    $this->actingAs($session_user);

    expect(freshVersionActorResolver()->resolve())->toBe($session_user->getKey());
});

it('falls back to the system service account when nobody is signed in', function (): void {
    $system = createSystemAccount();

    expect(freshVersionActorResolver()->resolve())->toBe($system->getKey());
});

it('answers null when nobody is signed in and the service account is absent', function (): void {
    removeSystemAccount();

    expect(freshVersionActorResolver()->resolve())->toBeNull();
});

it('looks the system account up once per request', function (): void {
    createSystemAccount();
    $resolver = freshVersionActorResolver();
    $queries = 0;
    DB::listen(static function () use (&$queries): void {
        $queries++;
    });

    $resolver->resolve();
    $after_first_call = $queries;
    $resolver->resolve();
    $resolver->resolve();

    expect($after_first_call)->toBeGreaterThan(0)
        ->and($queries)->toBe($after_first_call);
});

it('prefers the explicit actor over the system account', function (): void {
    createSystemAccount();
    $explicit = User::factory()->create();

    expect(freshVersionActorResolver()->resolve($explicit))->toBe($explicit->getKey());
});

it('answers from a remembered miss until the system account is forgotten', function (): void {
    removeSystemAccount();
    $resolver = freshVersionActorResolver();

    expect($resolver->resolve())->toBeNull();

    $system = createSystemAccount();

    expect($resolver->resolve())->toBeNull();

    $resolver->forgetSystemAccount();

    expect($resolver->resolve())->toBe($system->getKey());
});

it('does not attribute an anonymous web request to the system account', function (): void {
    createSystemAccount();
    $resolver = freshVersionActorResolver();
    $property = new ReflectionProperty(app(), 'isRunningInConsole');
    $before = $property->getValue(app());
    $property->setValue(app(), false);

    try {
        expect($resolver->resolve())->toBeNull();
    } finally {
        $property->setValue(app(), $before);
    }
});
