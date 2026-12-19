<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Tests\Stubs\Versioning\ForeignOwnerArticle;
use Laraplate\Core\Tests\Stubs\Versioning\VersionedArticle;
use Laraplate\Core\Versioning\Data\VersionSetOptions;

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);

    Schema::create(VersionedArticle::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->timestamps();
    });

    Schema::create(ForeignOwnerArticle::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->unsignedBigInteger('user_id')->nullable();
        $table->timestamps();
    });
});

afterEach(function (): void {
    Schema::dropIfExists(VersionedArticle::TABLE);
    Schema::dropIfExists(ForeignOwnerArticle::TABLE);
});

function systemAccountForAttribution(): User
{
    $username = config('permission.users.system');
    $username = is_string($username) && $username !== '' ? $username : 'system';
    User::query()->withoutGlobalScopes()->where('username', $username)->forceDelete();

    return User::factory()->create(['username' => $username]);
}

function removeSystemAccountForAttribution(): void
{
    $username = config('permission.users.system');
    $username = is_string($username) && $username !== '' ? $username : 'system';
    User::query()->withoutGlobalScopes()->where('username', $username)->forceDelete();
}

/**
 * The newest version of a record and the set it belongs to, as the pair of users they name.
 *
 * @return array{version: int|null, set: int|null}
 */
function latestAttribution(string $model_class): array
{
    $version = Version::query()->where('versionable_type', new $model_class()->getMorphClass())->latest('id')->firstOrFail();
    $set = VersionSet::query()->findOrFail($version->version_set_id);

    return ['version' => $version->getAttribute('user_id'), 'set' => $set->getAttribute('user_id')];
}

it('attributes a version to the signed-in user, on the row and on its set', function (): void {
    $editor = User::factory()->create();
    systemAccountForAttribution();
    $this->actingAs($editor);

    $article = VersionedArticle::query()->create(['title' => 'First']);
    $article->update(['title' => 'Second']);

    expect(latestAttribution(VersionedArticle::class))->toBe(['version' => $editor->getKey(), 'set' => $editor->getKey()]);
});

it('attributes a version to the system account when nobody is signed in', function (): void {
    $system = systemAccountForAttribution();

    $article = VersionedArticle::query()->create(['title' => 'First']);
    $article->update(['title' => 'Second']);

    expect(latestAttribution(VersionedArticle::class))->toBe(['version' => $system->getKey(), 'set' => $system->getKey()]);
});

it('attributes a version to nobody when nobody is signed in and the service account is absent', function (): void {
    removeSystemAccountForAttribution();

    $article = VersionedArticle::query()->create(['title' => 'First']);
    $article->update(['title' => 'Second']);

    expect(latestAttribution(VersionedArticle::class))->toBe(['version' => null, 'set' => null]);
});

it('keeps a system actor declared on the set inside a request with a signed-in user', function (): void {
    $system = systemAccountForAttribution();
    $customer = User::factory()->create();
    $this->actingAs($customer);
    $article = VersionedArticle::query()->create(['title' => 'First']);

    $article->withinRevision(
        fn () => $article->update(['title' => 'Fired by the system']),
        new VersionSetOptions(actor: $system),
    );

    expect(latestAttribution(VersionedArticle::class))->toBe(['version' => $system->getKey(), 'set' => $system->getKey()]);
});

it('answers getVersionUserId from the resolver for every caller that asks it', function (): void {
    $editor = User::factory()->create();
    $system = systemAccountForAttribution();
    $article = VersionedArticle::query()->create(['title' => 'First']);

    expect($article->getVersionUserId())->toBe($system->getKey());

    $this->actingAs($editor);
    app()->forgetScopedInstances();

    expect($article->getVersionUserId())->toBe($editor->getKey());
});

it('does not attribute a version to a user_id column that means something else', function (): void {
    $owner = User::factory()->create();
    $editor = User::factory()->create();
    systemAccountForAttribution();
    $this->actingAs($editor);

    $article = ForeignOwnerArticle::query()->create(['title' => 'First', 'user_id' => $owner->getKey()]);
    $article->update(['title' => 'Edited by somebody else']);

    expect(latestAttribution(ForeignOwnerArticle::class))->toBe(['version' => $editor->getKey(), 'set' => $editor->getKey()]);
});

it('does not fall back to the owner column when nobody is signed in and the service account is absent', function (): void {
    $owner = User::factory()->create();
    removeSystemAccountForAttribution();

    $article = ForeignOwnerArticle::query()->create(['title' => 'First', 'user_id' => $owner->getKey()]);
    $article->update(['title' => 'Edited by a job']);

    expect(latestAttribution(ForeignOwnerArticle::class))->toBe(['version' => null, 'set' => null]);
});

it('keeps a set opened without an actor in agreement with its own rows', function (): void {
    $editor = User::factory()->create();
    systemAccountForAttribution();
    $this->actingAs($editor);
    $article = VersionedArticle::query()->create(['title' => 'First']);

    $article->withinRevision(
        fn () => $article->update(['title' => 'Recovered']),
        new VersionSetOptions(reason: 'recovered'),
    );

    expect(latestAttribution(VersionedArticle::class))->toBe(['version' => $editor->getKey(), 'set' => $editor->getKey()]);
});

it('lets a nested set of the same root join an outer set whose actor is the system account', function (): void {
    $system = systemAccountForAttribution();
    $this->actingAs(User::factory()->create());
    $article = VersionedArticle::query()->create(['title' => 'First']);

    $article->withinRevision(function () use ($article): void {
        $article->withinRevision(fn () => $article->update(['title' => 'Inner']));
    }, new VersionSetOptions(actor: $system));

    expect(latestAttribution(VersionedArticle::class))->toBe(['version' => $system->getKey(), 'set' => $system->getKey()]);
});

it('attributes a nested set of another root to the actor of the outer set', function (): void {
    $system = systemAccountForAttribution();
    $this->actingAs(User::factory()->create());
    $outer = VersionedArticle::query()->create(['title' => 'Outer']);
    $inner = VersionedArticle::query()->create(['title' => 'Inner']);

    $outer->withinRevision(function () use ($inner): void {
        $inner->withinRevision(fn () => $inner->update(['title' => 'Edited inside']));
    }, new VersionSetOptions(actor: $system));

    $set = VersionSet::query()->where('root_id', (string) $inner->getKey())->latest('id')->firstOrFail();

    expect($set->getAttribute('user_id'))->toBe($system->getKey());
});
