<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\SearchQueryStat;
use Laraplate\Core\Services\Crud\CrudService;
use Laraplate\Core\Services\Crud\DTOs\FacetPage;
use Laraplate\Core\Services\Crud\DTOs\FacetQuery;
use Laraplate\Core\Services\Crud\DTOs\FacetSort;
use Laraplate\Core\Tests\Support\AggregateTestKit;

function facet_values_superadmin(): User
{
    $role = Role::factory()->create(['name' => config('permission.roles.superadmin'), 'guard_name' => 'web']);
    $user = User::factory()->create(['name' => 'zzz-superadmin']);
    $user->assignRole($role);
    auth()->login($user);

    return $user;
}

function facet_values_service(User $actor, ?FiltersGroup $filters, FacetQuery $facet): FacetPage
{
    $base = AggregateTestKit::listData(new User, $filters);
    $base->request->setUserResolver(fn (): User => $actor);

    return app(CrudService::class)->facetValues($base, $facet);
}

it('groups, paginates and counts open facet values with the double counter', function (): void {
    $admin = facet_values_superadmin();
    User::factory()->count(3)->create(['name' => 'Ada']);
    User::factory()->count(2)->create(['name' => 'Bob']);
    User::factory()->create(['name' => 'Cy']);

    $page = facet_values_service($admin, null, new FacetQuery(groupBy: 'name', sort: FacetSort::CountDesc));

    // 4 distinct names (Ada, Bob, Cy, superadmin), most frequent first.
    expect($page->distinctValues)->toBe(4)
        ->and($page->values[0]['key'])->toBe('Ada')
        ->and($page->values[0]['count'])->toBe(3)
        ->and($page->values[0]['total'])->toBe(3)
        ->and($page->values[1]['key'])->toBe('Bob')
        ->and($page->values[1]['count'])->toBe(2);
});

it('keeps total unfiltered while count reflects a base filter on another field', function (): void {
    $admin = facet_values_superadmin();
    User::factory()->create(['name' => 'Ada', 'email' => 'a-keep@example.test']);
    User::factory()->create(['name' => 'Ada', 'email' => 'a-drop@example.test']);
    User::factory()->create(['name' => 'Bob', 'email' => 'b-keep@example.test']);

    $filters = new FiltersGroup([new Filter('email', '%keep%', FilterOperator::Like)]);
    $page = facet_values_service($admin, $filters, new FacetQuery(groupBy: 'name', sort: FacetSort::KeyAsc));

    $byKey = collect($page->values)->keyBy('key');

    expect($byKey['Ada']['total'])->toBe(2)
        ->and($byKey['Ada']['count'])->toBe(1)
        ->and($byKey['Bob']['total'])->toBe(1)
        ->and($byKey['Bob']['count'])->toBe(1);
});

it('paginates the facet itself and reports the distinct-value count', function (): void {
    $admin = facet_values_superadmin();
    User::factory()->count(3)->create(['name' => 'Ada']);
    User::factory()->count(2)->create(['name' => 'Bob']);

    $first = facet_values_service($admin, null, new FacetQuery(groupBy: 'name', perPage: 1, page: 1, sort: FacetSort::CountDesc));
    $second = facet_values_service($admin, null, new FacetQuery(groupBy: 'name', perPage: 1, page: 2, sort: FacetSort::CountDesc));

    expect($first->values)->toHaveCount(1)
        ->and($first->values[0]['key'])->toBe('Ada')
        ->and($first->distinctValues)->toBe(3) // Ada, Bob, superadmin
        ->and($second->values)->toHaveCount(1)
        ->and($second->values[0]['key'])->toBe('Bob');
});

it('searches within the facet values by key', function (): void {
    $admin = facet_values_superadmin();
    User::factory()->create(['name' => 'Ada']);
    User::factory()->create(['name' => 'Adam']);
    User::factory()->create(['name' => 'Bob']);

    // 'Ada' matches both 'Ada' and 'Adam' but not the seeded superadmin, so the
    // facet's own value search is exercised without colliding with 'superadmin'.
    $page = facet_values_service($admin, null, new FacetQuery(groupBy: 'name', search: 'Ada', sort: FacetSort::KeyAsc));

    expect($page->distinctValues)->toBe(2)
        ->and(collect($page->values)->pluck('key')->all())->toBe(['Ada', 'Adam']);
});

it('resolves display fields per key in the key/label two-step', function (): void {
    $admin = facet_values_superadmin();
    User::factory()->count(2)->create(['name' => 'Ada']);

    $page = facet_values_service($admin, null, new FacetQuery(groupBy: 'name', fields: ['name'], sort: FacetSort::CountDesc));

    $ada = collect($page->values)->firstWhere('key', 'Ada');

    expect($ada['attributes'])->toBe(['name' => 'Ada']);
});

it('resolves a single-hop BelongsTo label whose foreign key is the group key', function (): void {
    $admin = facet_values_superadmin();

    $license = License::factory()->create(['uuid' => Str::uuid()->toString()]);
    User::factory()->count(2)->create(['license_id' => $license->id]);

    // Group by the foreign key, label from the related license.
    $page = facet_values_service($admin, null, new FacetQuery(
        groupBy: 'license_id',
        fields: ['license.uuid'],
        sort: FacetSort::CountDesc,
    ));

    $row = collect($page->values)->firstWhere('key', $license->id);

    expect($row['count'])->toBe(2)
        ->and($row['attributes'])->toBe(['license.uuid' => $license->uuid]);
});

test('a display field of a facet must be a readable attribute', function (string $field): void {
    $admin = facet_values_superadmin();
    $license = License::factory()->create(['uuid' => Str::uuid()->toString()]);
    User::factory()->create(['license_id' => $license->id]);

    expect(fn (): FacetPage => facet_values_service($admin, null, new FacetQuery(groupBy: 'license_id', fields: [$field])))
        ->toThrow(InvalidArgumentException::class);
})->with(['nope', 'colour', 'isValid', 'license.nope', 'license.colour', 'license.isDraft']);

test('a display field of a facet can be any column of the row', function (): void {
    $admin = facet_values_superadmin();
    $row = SearchQueryStat::query()->create(['query' => 'ada', 'locale' => 'en', 'model' => User::class, 'day' => '2026-01-01', 'searches' => 2, 'low_result_searches' => 0, 'result_sum' => 4]);

    $base = AggregateTestKit::listData(new SearchQueryStat);
    $base->request->setUserResolver(fn (): User => $admin);
    $page = app(CrudService::class)->facetValues($base, new FacetQuery(groupBy: 'id', fields: ['query', 'locale']));

    expect($page->values[0])->toMatchArray(['key' => $row->id, 'attributes' => ['query' => 'ada', 'locale' => 'en']]);
});

it('sorts an open facet by a relation label via a correlated subquery', function (): void {
    $admin = facet_values_superadmin();

    // uuid order (0001 < 0002) is the opposite of count order (3 > 2), so a label
    // sort must reorder against count_desc to prove it takes effect.
    $first = License::factory()->create(['uuid' => '00000000-0000-0000-0000-000000000001']);
    $second = License::factory()->create(['uuid' => '00000000-0000-0000-0000-000000000002']);
    User::factory()->count(2)->create(['license_id' => $first->id]);
    User::factory()->count(3)->create(['license_id' => $second->id]);

    $page = facet_values_service($admin, null, new FacetQuery(
        groupBy: 'license_id',
        fields: ['license.uuid'],
        sort: FacetSort::LabelAsc,
        labelField: 'license.uuid',
    ));

    // The superadmin has no license (null key) and sorts to an end per DB null
    // ordering; assert the relative order of the two labelled keys.
    expect(collect($page->values)->pluck('key')->filter()->values()->all())->toBe([$first->id, $second->id]);
});

it('searches an open facet by a relation label', function (): void {
    $admin = facet_values_superadmin();

    $matching = License::factory()->create(['uuid' => '00000000-0000-0000-0000-0000000000aa']);
    $other = License::factory()->create(['uuid' => '00000000-0000-0000-0000-0000000000bb']);
    User::factory()->create(['license_id' => $matching->id]);
    User::factory()->create(['license_id' => $other->id]);

    $page = facet_values_service($admin, null, new FacetQuery(
        groupBy: 'license_id',
        labelField: 'license.uuid',
        search: '0000aa',
    ));

    expect($page->distinctValues)->toBe(1)
        ->and(collect($page->values)->pluck('key')->all())->toBe([$matching->id]);
});

it('skips relation labels that are not a BelongsTo keyed by the group key', function (): void {
    $admin = facet_values_superadmin();
    User::factory()->count(2)->create(['name' => 'Ada']);

    // `license` is a BelongsTo keyed by license_id, not by `name`, so it cannot be
    // resolved from a name-grouped page: its field is dropped, not guessed.
    $page = facet_values_service($admin, null, new FacetQuery(
        groupBy: 'name',
        fields: ['license.uuid'],
        sort: FacetSort::CountDesc,
    ));

    $ada = collect($page->values)->firstWhere('key', 'Ada');

    expect($ada['attributes'])->toBe([]);
});
