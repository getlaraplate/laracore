<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Authorization\RetrievedSelectGuard;
use Laraplate\Core\Casts\ListRequestData;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Stubs\CrudOperationsHarness;

/**
 * @param  array<string, mixed>  $props
 */
function has_crud_operations_make_list_request_data(array $props): ListRequestData
{
    $ref = new ReflectionClass(ListRequestData::class);

    /** @var ListRequestData $data */
    $data = $ref->newInstanceWithoutConstructor();

    $set = function (object $obj, string $prop, mixed $value): void {
        $p = new ReflectionProperty($obj, $prop);
        $p->setAccessible(true);
        $p->setValue($obj, $value);
    };

    foreach ($props as $key => $value) {
        $set($data, $key, $value);
    }

    return $data;
}

beforeEach(function (): void {
    Auth::logout();
});

it('listByPagination applies skip and take from from and to', function (): void {
    $harness = new CrudOperationsHarness();
    $filters = has_crud_operations_make_list_request_data([
        'from' => 2,
        'to' => 3,
    ]);

    $query = User::query();
    $harness->exposeListByPagination($query, $filters, 100);

    expect($query->getQuery()->offset)->toBe(1)
        ->and($query->getQuery()->limit)->toBe(2);
});

it('listByFromTo skips when to is null without executing invalid sqlite offset-only queries', function (): void {
    $harness = new CrudOperationsHarness();
    $filters = has_crud_operations_make_list_request_data([
        'from' => 5,
        'to' => null,
    ]);

    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('skip')->once()->with(4)->andReturnSelf();
    $query->shouldReceive('get')->once()->andReturn(new EloquentCollection);

    /** @var Builder<User> $query */
    $harness->exposeListByFromTo($query, $filters, 10);
});

it('listByOthers returns count when count flag is true', function (): void {
    $harness = new CrudOperationsHarness();
    $filters = has_crud_operations_make_list_request_data([
        'limit' => 10,
        'take' => 5,
        'count' => true,
    ]);

    $query = User::query();
    $result = $harness->exposeListByOthers($query, $filters, 42);

    expect($result)->toBe(42);
});

it('listByOthers applies take when limit is set and count is false', function (): void {
    $harness = new CrudOperationsHarness();
    $filters = has_crud_operations_make_list_request_data([
        'limit' => 10,
        'take' => 3,
        'count' => false,
    ]);

    $query = User::query();
    $harness->exposeListByOthers($query, $filters, 100);

    expect($query->getQuery()->limit)->toBe(3);
});

it('applySorting adds order by clauses', function (): void {
    $harness = new CrudOperationsHarness();
    $query = User::query();
    $harness->exposeApplySorting($query, [
        ['field' => 'username', 'direction' => 'desc'],
        ['field' => 'id'],
    ]);

    $orders = $query->getQuery()->orders;

    expect($orders)->toHaveCount(2)
        ->and($orders[0]['column'])->toBe('username')
        ->and($orders[0]['direction'])->toBe('desc')
        ->and($orders[1]['direction'])->toBe('asc');
});

it('getCacheKey includes table, params hash and guest when unauthenticated', function (): void {
    $harness = new CrudOperationsHarness();
    $user = new User;
    $user->setTable('users');

    $key = $harness->exposeGetCacheKey($user, ['a' => 1]);

    expect($key)->toStartWith('crud:users:')
        ->and($key)->toEndWith(':guest');
});

it('getCacheKey includes authenticated user id', function (): void {
    $user = User::factory()->create();
    Auth::login($user);

    $harness = new CrudOperationsHarness();
    $model = new User;
    $model->setTable('users');

    $key = $harness->exposeGetCacheKey($model, []);

    expect($key)->toEndWith(':' . (string) $user->getAuthIdentifier());
});

it('removeNonFillableProperties strips keys not in fillable', function (): void {
    $harness = new CrudOperationsHarness();
    $model = new User;
    $values = ['username' => 'x', 'not_fillable' => 'y'];

    $discarded = $harness->exposeRemoveNonFillableProperties($model, $values);

    expect($values)->not->toHaveKey('not_fillable')
        ->and($discarded)->not->toBeEmpty();
});

it('applyGroupBy returns same collection when group by is empty', function (): void {
    $harness = new CrudOperationsHarness();
    $data = new EloquentCollection([['k' => 'a']]);

    $out = $harness->exposeApplyGroupBy($data, []);

    expect($out)->toBe($data);
});

it('applyGroupBy groups collection by keys', function (): void {
    $harness = new CrudOperationsHarness();
    $data = new EloquentCollection([
        (object) ['type' => 'a'],
        (object) ['type' => 'b'],
        (object) ['type' => 'a'],
    ]);

    $grouped = $harness->exposeApplyGroupBy($data, ['type']);

    expect($grouped)->toHaveKeys(['a', 'b']);
});

it('applyFilter supports like, in, between and default operators', function (): void {
    $harness = new CrudOperationsHarness();

    $q1 = User::query();
    $harness->exposeApplyFilter($q1, 'username', ['value' => 'foo', 'operator' => 'like']);
    expect($q1->toSql())->toContain('like');

    $q2 = User::query();
    $harness->exposeApplyFilter($q2, 'id', ['value' => [1, 2], 'operator' => 'in']);
    expect($q2->toSql())->toContain('in');

    $q3 = User::query();
    $harness->exposeApplyFilter($q3, 'created_at', ['value' => ['2020-01-01', '2020-12-31'], 'operator' => 'between']);
    expect($q3->toSql())->toContain('between');

    $q4 = User::query();
    $harness->exposeApplyFilter($q4, 'id', ['value' => 5, 'operator' => '=']);
    $bindings = $q4->getBindings();
    expect($bindings)->toContain(5);
});

/**
 * The select a paginated list ran for the query, global scopes included.
 *
 * @param  Builder<User>  $query
 */
function has_crud_operations_paginated_sql(Builder $query, ListRequestData $filters, int $totalRecords): string
{
    $connection = DB::connection($query->getModel()->getConnectionName());
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    RetrievedSelectGuard::without(User::class, fn (): EloquentCollection => (new CrudOperationsHarness())->exposeListByPagination($query, $filters, $totalRecords));

    $queries = $connection->getQueryLog();
    $connection->disableQueryLog();

    return (string) end($queries)['query'];
}

it('listByPagination reads a counted tail page from the end with the order reversed', function (): void {
    $filters = has_crud_operations_make_list_request_data(['from' => 91, 'to' => 100, 'totals' => true]);
    $query = User::query()->orderBy('username', 'desc')->orderBy((new User)->getQualifiedKeyName());

    // 95 rows: page 91..100 holds rows 91..95, the last five, read with no offset from the end.
    expect(has_crud_operations_paginated_sql($query, $filters, 95))
        ->toEndWith('order by "username" asc, "users"."id" desc limit 5 offset 0');
});

it('listByPagination reverses the orders a global scope adds with the others', function (): void {
    $filters = has_crud_operations_make_list_request_data(['from' => 91, 'to' => 100, 'totals' => true]);
    $query = User::query()->withGlobalScope('ordered_by_key', static function (Builder $scoped): void {
        $scoped->orderBy($scoped->getModel()->getQualifiedKeyName());
    });

    $sql = has_crud_operations_paginated_sql($query, $filters, 100);

    // Applied once and reversed, not added again in its forward direction when the copy runs.
    expect($sql)->toEndWith('order by "users"."id" desc limit 10 offset 0')
        ->and(mb_substr_count($sql, 'order by'))->toBe(1);
});

it('listByPagination keeps the forward offset when an order cannot be reversed', function (): void {
    $filters = has_crud_operations_make_list_request_data(['from' => 91, 'to' => 100, 'totals' => true]);
    $query = User::query()->orderByRaw('username desc')->orderBy((new User)->getQualifiedKeyName());

    expect(has_crud_operations_paginated_sql($query, $filters, 100))
        ->toEndWith('order by username desc, "users"."id" asc limit 10 offset 90');
});

it('listByPagination keeps the forward offset when the primary key is not among the orders', function (): void {
    $filters = has_crud_operations_make_list_request_data(['from' => 91, 'to' => 100, 'totals' => true]);
    $query = User::query()->orderBy('username');

    expect(has_crud_operations_paginated_sql($query, $filters, 100))
        ->toEndWith('order by "username" asc limit 10 offset 90');
});

it('listByPagination keeps the forward offset in look-ahead mode', function (): void {
    $filters = has_crud_operations_make_list_request_data(['from' => 91, 'to' => 100, 'totals' => false]);
    $query = User::query()->orderBy((new User)->getQualifiedKeyName());

    expect(has_crud_operations_paginated_sql($query, $filters, 0))
        ->toEndWith('order by "users"."id" asc limit 11 offset 90');
});
