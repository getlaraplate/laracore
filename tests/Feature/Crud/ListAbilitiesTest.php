<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Contracts\ICacheLabelIndex;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Cache\SpyLabelIndex;
use Laraplate\Core\Tests\Support\Unattended;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    app()->instance(ICacheLabelIndex::class, new SpyLabelIndex());
});

/**
 * A caller that reads settings and may update and delete them, with a row ACL on both writes: ids above $threshold.
 *
 * @return array{0: User, 1: list<ACL>}
 */
function listAbilitiesCaller(int $threshold): array
{
    $role = Role::query()->create(['name' => 'list_abilities_' . uniqid(), 'guard_name' => 'web']);
    $acls = [];

    foreach (['select', 'update', 'delete'] as $operation) {
        $permission = Permission::query()->firstOrCreate(['name' => PermissionName::forModel(new Setting(), $operation), 'guard_name' => 'web']);
        $role->givePermissionTo($permission);

        if ($operation === 'select') {
            continue;
        }

        $acl = new ACL;
        $acl->setSkipValidation(true);
        $acl->forceFill([
            'permission_id' => $permission->id,
            'role_id' => $role->id,
            'filters' => new FiltersGroup([new Filter('id', $threshold, FilterOperator::Great)]),
            'unrestricted' => false,
            'priority' => 10,
            'is_active' => true,
        ]);
        $acl->save();
        $acls[] = $acl;
    }

    $caller = User::factory()->create();
    $caller->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return [$caller, $acls];
}

/**
 * @return list<int>
 */
function listAbilitiesSettings(int $count): array
{
    $ids = [];

    foreach (range(1, $count) as $i) {
        $ids[] = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'list_abilities_' . $i . '_' . uniqid()])->getKey();
    }

    sort($ids);

    return $ids;
}

/**
 * @param  array<string, mixed>  $query
 */
function listAbilitiesUrl(array $query = []): string
{
    return route('core.crud.list', ['module' => 'core', 'entity' => 'settings'])
        . '?' . http_build_query(['sort' => [['property' => 'id', 'direction' => 'asc']], ...$query]);
}

/**
 * How many queries the call runs that read the settings table.
 */
function listAbilitiesTableQueries(Closure $call): int
{
    $count = 0;
    $recording = true;
    $table = (new Setting())->getTable();

    DB::listen(static function (QueryExecuted $query) use (&$count, &$recording, $table): void {
        if ($recording && str_contains($query->sql, '"' . $table . '"')) {
            $count++;
        }
    });

    try {
        $call();
    } finally {
        $recording = false;
    }

    return $count;
}

/**
 * How many queries by key (`where ... id in (...)`) the call runs on the settings table.
 */
function listAbilitiesKeyQueries(Closure $call): int
{
    $count = 0;
    $recording = true;
    $table = preg_quote(new Setting()->getTable(), '/');

    DB::listen(static function (QueryExecuted $query) use (&$count, &$recording, $table): void {
        if ($recording && preg_match('/from\s+[`"]' . $table . '[`"]\s+where\s+[`"]' . $table . '[`"]\.[`"]id[`"]\s+in\s*\(/i', $query->sql) === 1) {
            $count++;
        }
    });

    try {
        $call();
    } finally {
        $recording = false;
    }

    return $count;
}

it('adds abilities to each row only when asked', function (): void {
    $ids = listAbilitiesSettings(4);
    [$caller] = listAbilitiesCaller($ids[1]);
    $this->actingAs($caller);

    $with = $this->getJson(listAbilitiesUrl(['abilities' => ['update', 'delete']]))->assertOk()->json('data');
    $without = $this->getJson(listAbilitiesUrl())->assertOk()->json('data');

    foreach ($with as $row) {
        expect($row['_abilities'])->toBe(['update' => $row['id'] > $ids[1], 'delete' => $row['id'] > $ids[1]]);
    }

    expect(collect($with)->pluck('id')->all())->toContain(...$ids)
        ->and(collect($with)->firstWhere('id', $ids[0])['_abilities'])->toBe(['update' => false, 'delete' => false])
        ->and(collect($with)->firstWhere('id', $ids[3])['_abilities'])->toBe(['update' => true, 'delete' => true]);

    foreach ($without as $row) {
        expect($row)->not->toHaveKey('_abilities');
    }
});

it('adds no query by key without the option and two with it', function (): void {
    $ids = listAbilitiesSettings(6);
    [$caller] = listAbilitiesCaller($ids[2]);
    $this->actingAs($caller);

    $absent = listAbilitiesKeyQueries(fn () => $this->getJson(listAbilitiesUrl(['no_cache' => 1]))->assertOk());
    $present = listAbilitiesKeyQueries(fn () => $this->getJson(listAbilitiesUrl(['no_cache' => 1, 'abilities' => ['update', 'delete']]))->assertOk());

    expect($absent)->toBe(0)->and($present)->toBe(2);
});

it('names the evaluated operations in the meta', function (): void {
    $ids = listAbilitiesSettings(2);
    [$caller] = listAbilitiesCaller($ids[0]);
    $this->actingAs($caller);

    $this->getJson(listAbilitiesUrl(['abilities' => ['delete']]))->assertOk()->assertJsonPath('meta.abilities', ['delete']);

    expect($this->getJson(listAbilitiesUrl())->assertOk()->json('meta'))->not->toHaveKey('abilities');
});

it('does not share a cached list between callers with different ACL', function (): void {
    $ids = listAbilitiesSettings(4);
    [$low] = listAbilitiesCaller($ids[0]);
    [$high] = listAbilitiesCaller($ids[2]);
    $url = listAbilitiesUrl(['abilities' => ['update']]);

    $abilitiesOf = static fn (array $data): array => collect($data)->mapWithKeys(static fn (array $row): array => [$row['id'] => $row['_abilities']['update']])->all();

    $this->actingAs($low);
    $low_first = $abilitiesOf($this->getJson($url)->assertOk()->json('data'));
    $low_cached_queries = listAbilitiesTableQueries(function () use ($url, $abilitiesOf, &$low_cached): void {
        $low_cached = $abilitiesOf($this->getJson($url)->assertOk()->json('data'));
    });
    $this->flushSession();
    Auth::forgetGuards();
    $this->actingAs($high);
    $high_answer = $abilitiesOf($this->getJson($url)->assertOk()->json('data'));

    expect($low_cached_queries)->toBe(0)
        ->and($low_cached)->toBe($low_first)
        ->and($low_first[$ids[1]])->toBeTrue()
        ->and($high_answer[$ids[1]])->toBeFalse()
        ->and($high_answer[$ids[3]])->toBeTrue();
});

it('shows a changed acl in the next list', function (): void {
    $ids = listAbilitiesSettings(4);
    [$caller, $acls] = listAbilitiesCaller($ids[2]);
    $this->actingAs($caller);
    $url = listAbilitiesUrl(['abilities' => ['update']]);

    $before = collect($this->getJson($url)->assertOk()->json('data'))->firstWhere('id', $ids[1]);
    $repeat_queries = listAbilitiesTableQueries(fn () => $this->getJson($url)->assertOk());

    $update_acl = $acls[0];
    $update_acl->setSkipValidation(true);
    $update_acl->filters = new FiltersGroup([new Filter('id', $ids[0], FilterOperator::Great)]);
    Unattended::run(static fn () => $update_acl->save());

    $after = collect($this->getJson($url)->assertOk()->json('data'))->firstWhere('id', $ids[1]);

    expect($repeat_queries)->toBe(0)
        ->and($before['_abilities']['update'])->toBeFalse()
        ->and($after['_abilities']['update'])->toBeTrue();
});

it('runs the same two key queries for a small and a large page', function (): void {
    $ids = listAbilitiesSettings(40);
    [$caller] = listAbilitiesCaller($ids[2]);
    $this->actingAs($caller);

    $small = listAbilitiesKeyQueries(fn () => $this->getJson(listAbilitiesUrl(['no_cache' => 1, 'limit' => 3, 'abilities' => ['update', 'delete']]))->assertOk());
    $large = listAbilitiesKeyQueries(fn () => $this->getJson(listAbilitiesUrl(['no_cache' => 1, 'limit' => 40, 'abilities' => ['update', 'delete']]))->assertOk());

    expect($small)->toBe(2)->and($large)->toBe(2);
});

it('keeps a cached list per set of requested operations', function (): void {
    $ids = listAbilitiesSettings(4);
    [$caller] = listAbilitiesCaller($ids[1]);
    $this->actingAs($caller);

    foreach ([['update'], ['delete'], ['update', 'delete'], ['update']] as $operations) {
        $response = $this->getJson(listAbilitiesUrl(['abilities' => $operations]))->assertOk();

        expect($response->json('meta.abilities'))->toBe($operations);

        foreach ($response->json('data') as $row) {
            expect(array_keys($row['_abilities']))->toBe($operations);
        }
    }
});

it('leaves the abilities out of a grouped list that has rows', function (): void {
    listAbilitiesSettings(4);
    [$caller] = listAbilitiesCaller(0);
    $this->actingAs($caller);

    $response = $this->getJson(listAbilitiesUrl(['abilities' => ['update'], 'group_by' => ['group_name']]))->assertOk();

    expect($response->json('data'))->not->toBeEmpty()
        ->and($response->json('meta'))->not->toHaveKey('abilities')
        ->and(json_encode($response->json()))->not->toContain('"_abilities"');
});
