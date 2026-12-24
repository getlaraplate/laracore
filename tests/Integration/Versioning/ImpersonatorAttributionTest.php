<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\RevertMode;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Tests\Stubs\Versioning\VersionedArticle;
use Laraplate\Core\Versioning\Data\VersionSetOptions;
use Laraplate\Core\Versioning\VersionActorResolver;

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);

    Schema::create(VersionedArticle::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists(VersionedArticle::TABLE);
});

/**
 * The effective user and the impersonator the newest version of an article and its set carry.
 *
 * @return array{version_user: int|null, version_impersonator: int|null, set_user: int|null, set_impersonator: int|null}
 */
function latestImpersonation(): array
{
    $version = Version::query()->where('versionable_type', new VersionedArticle()->getMorphClass())->latest('id')->firstOrFail();
    $set = VersionSet::query()->findOrFail($version->version_set_id);

    return [
        'version_user' => $version->getAttribute('user_id'),
        'version_impersonator' => $version->getAttribute('impersonator_id'),
        'set_user' => $set->getAttribute('user_id'),
        'set_impersonator' => $set->getAttribute('impersonator_id'),
    ];
}

it('stores the impersonator next to the effective user, on the set and on its rows', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $this->actingAs($admin);
    $admin->impersonate($editor);

    $article = VersionedArticle::query()->create(['title' => 'First']);
    $article->update(['title' => 'Second']);

    expect(latestImpersonation())->toBe([
        'version_user' => $editor->getKey(),
        'version_impersonator' => $admin->getKey(),
        'set_user' => $editor->getKey(),
        'set_impersonator' => $admin->getKey(),
    ]);
});

it('stores a null impersonator when nobody impersonates', function (): void {
    $editor = User::factory()->create();
    $this->actingAs($editor);

    $article = VersionedArticle::query()->create(['title' => 'First']);
    $article->update(['title' => 'Second']);

    expect(latestImpersonation())->toBe([
        'version_user' => $editor->getKey(),
        'version_impersonator' => null,
        'set_user' => $editor->getKey(),
        'set_impersonator' => null,
    ]);
});

it('stops recording the impersonator once the impersonation ends', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $this->actingAs($admin);
    $admin->impersonate($editor);
    $editor->leaveImpersonation();
    app()->forgetScopedInstances();

    $article = VersionedArticle::query()->create(['title' => 'First']);
    $article->update(['title' => 'Second']);

    expect(latestImpersonation()['set_impersonator'])->toBeNull();
});

it('records no impersonator on a set whose actor is not the impersonated user', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $system = User::factory()->create();
    $this->actingAs($admin);
    $admin->impersonate($editor);
    $article = VersionedArticle::query()->create(['title' => 'First']);

    $article->withinRevision(
        fn () => $article->update(['title' => 'Fired by the system']),
        new VersionSetOptions(actor: $system),
    );

    expect(latestImpersonation())->toBe([
        'version_user' => $system->getKey(),
        'version_impersonator' => null,
        'set_user' => $system->getKey(),
        'set_impersonator' => null,
    ]);
});

it('names the impersonator only for the user the session acts as', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $other = User::factory()->create();
    $this->actingAs($admin);
    $admin->impersonate($editor);
    app()->forgetInstance(VersionActorResolver::class);
    $resolver = resolve(VersionActorResolver::class);

    expect($resolver->impersonatorFor($editor->getKey()))->toBe($admin->getKey())
        ->and($resolver->impersonatorFor($other->getKey()))->toBeNull()
        ->and($resolver->impersonatorFor(null))->toBeNull();
});

it('keeps the pair of a set opened without an actor in agreement with its rows', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $this->actingAs($admin);
    $admin->impersonate($editor);
    $article = VersionedArticle::query()->create(['title' => 'First']);

    $article->withinRevision(
        fn () => $article->update(['title' => 'Recovered']),
        new VersionSetOptions(reason: 'recovered'),
    );

    expect(latestImpersonation())->toBe([
        'version_user' => $editor->getKey(),
        'version_impersonator' => $admin->getKey(),
        'set_user' => $editor->getKey(),
        'set_impersonator' => $admin->getKey(),
    ]);
});

it('records no impersonator when the signed-in user on another guard is the impersonator himself', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $this->actingAs($admin);
    $admin->impersonate($editor);
    // The session still says "impersonated by the admin" while a panel on another guard acts as the admin.
    auth()->setUser($admin);
    app()->forgetInstance(VersionActorResolver::class);

    $article = VersionedArticle::query()->create(['title' => 'First']);
    $article->update(['title' => 'Second']);

    expect(latestImpersonation())->toBe([
        'version_user' => $admin->getKey(),
        'version_impersonator' => null,
        'set_user' => $admin->getKey(),
        'set_impersonator' => null,
    ]);
});

it('keeps the reverting user and impersonator of a revert as its own pair', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $article = VersionedArticle::query()->create(['title' => 'First']);
    $created = (int) $article->currentRevision();
    $article->update(['title' => 'Second']);
    $current = (int) $article->currentRevision();

    $this->actingAs($admin);
    $admin->impersonate($editor);
    app()->forgetInstance(VersionActorResolver::class);
    $article->revertToRevision($created, $current, RevertMode::Scalar);

    expect(latestImpersonation())->toBe([
        'version_user' => $editor->getKey(),
        'version_impersonator' => $admin->getKey(),
        'set_user' => $editor->getKey(),
        'set_impersonator' => $admin->getKey(),
    ]);
});

it('keeps the nested sets of one request on the same pair', function (): void {
    $admin = User::factory()->create();
    $editor = User::factory()->create();
    $this->actingAs($admin);
    $admin->impersonate($editor);
    $outer = VersionedArticle::query()->create(['title' => 'Outer']);
    $inner = VersionedArticle::query()->create(['title' => 'Inner']);

    $outer->withinRevision(function () use ($outer, $inner): void {
        $outer->update(['title' => 'Outer edited']);
        $inner->withinRevision(fn () => $inner->update(['title' => 'Inner edited']));
    });

    $pairs = VersionSet::query()->latest('id')->take(2)->get()
        ->map(fn (VersionSet $set): array => [$set->getAttribute('user_id'), $set->getAttribute('impersonator_id')])
        ->unique()
        ->values()
        ->all();

    expect($pairs)->toBe([[$editor->getKey(), $admin->getKey()]]);
});
