<?php

declare(strict_types=1);

use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Versioning\HistoryCompactor;
use Laraplate\Core\Versioning\VersionStrategyCache;

/**
 * The history route answers for the one record its key names: the record and its versions, never the versions of
 * another row of the same table, and never a "several records matched" error because the key was left out of the query.
 */
function crudHistoryRouteParams(): array
{
    return ['module' => 'core', 'entity' => 'users'];
}

beforeEach(function (): void {
    $this->actor = User::factory()->create();
    $this->actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($this->actor);
});

function crudHistoryVersionedUser(string $name): User
{
    $user = User::factory()->create(['name' => $name]);
    $versioned = User::query()->withoutGlobalScopes()->findOrFail($user->getKey());
    $versioned->versionStrategy = VersionStrategy::SNAPSHOT;

    Version::createForModel($versioned, [], null, VersionStrategy::SNAPSHOT);

    return $user;
}

it('answers the history of the record the key names, not of another row', function (): void {
    $first = crudHistoryVersionedUser('first');
    $second = crudHistoryVersionedUser('second');

    expect($first->versions()->count())->toBe(1)
        ->and($second->versions()->count())->toBe(1);

    $response = $this->getJson(
        route('core.crud.history', crudHistoryRouteParams()) . '?' . http_build_query(['id' => $second->id]),
    );

    $response->assertOk();

    expect($response->json('data.record.id'))->toBe($second->id)
        ->and($response->json('data.history'))->not->toBeEmpty();

    $history_ids = collect($response->json('data.history'))->pluck('id')->sort()->values()->all();

    expect($history_ids)->toBe($second->versions()->pluck('id')->sort()->values()->all());
});

it('tells where a compaction cut the history, null for a record never compacted (D46)', function (): void {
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
        // Inside an application transaction, so every set is captured atomically and the history may be compacted
        // (D47, D59).
        $connection = (new User)->getConnection();
        $user = $connection->transaction(static fn (): User => User::factory()->create(['name' => 'First']));
        $connection->transaction(static fn (): bool => $user->update(['name' => 'Second']));
        $cut = (int) $user->currentRevision();
        $connection->transaction(static fn (): bool => $user->update(['name' => 'Third']));
        $url = route('core.crud.history', crudHistoryRouteParams()) . '?' . http_build_query(['id' => $user->id]);

        expect($this->getJson($url)->assertOk()->json('data.compacted_before'))->toBeNull();

        app(HistoryCompactor::class)->compact($user, $cut);

        expect($this->getJson($url)->assertOk()->json('data.compacted_before'))->toBe($cut);
    } finally {
        VersionStrategyCache::flush();
    }
});
