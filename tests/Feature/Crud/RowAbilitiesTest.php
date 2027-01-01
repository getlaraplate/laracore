<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Modification;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Authorization\AuthorizationService;
use Laraplate\Core\Services\Crud\RowAbilities;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Support\Unattended;
use Spatie\Permission\PermissionRegistrar;

/**
 * @param  list<string>  $operations  Permissions of the model's table the caller's role holds
 */
function rowAbilitiesCaller(Model $model, array $operations): User
{
    $role = Role::query()->create(['name' => 'row_abilities_' . uniqid(), 'guard_name' => 'web']);

    foreach ($operations as $operation) {
        $role->givePermissionTo(Permission::query()->firstOrCreate([
            'name' => PermissionName::forModel($model, $operation),
            'guard_name' => 'web',
        ]));
    }

    $caller = User::factory()->create();
    $caller->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $caller->load('roles');
    Auth::login($caller);

    return $caller;
}

function rowAbilitiesAclAbove(Model $model, User $caller, string $operation, int $threshold): void
{
    $acl = new ACL;
    $acl->setSkipValidation(true);
    $acl->forceFill([
        'permission_id' => Permission::query()->where('name', PermissionName::forModel($model, $operation))->value('id'),
        'role_id' => $caller->roles->first()->id,
        'filters' => new FiltersGroup([new Filter('id', $threshold, FilterOperator::Great)]),
        'unrestricted' => false,
        'priority' => 10,
        'is_active' => true,
    ]);
    Unattended::run(static fn () => $acl->save());
}

function rowAbilitiesRequest(User $caller): Request
{
    $request = Request::create('/');
    $request->setUserResolver(static fn (): User => $caller);

    return $request;
}

/**
 * @return list<int>
 */
function rowAbilitiesSettings(int $count): array
{
    $ids = [];

    foreach (range(1, $count) as $i) {
        $ids[] = (int) Setting::factory()->persistedWithoutApprovalCapture()->create(['name' => 'row_abilities_' . $i . '_' . uniqid()])->getKey();
    }

    return $ids;
}

/**
 * @param  callable():mixed  $work
 */
function rowAbilitiesQueriesOnTable(string $table, callable $work): int
{
    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $work();

    $connection->disableQueryLog();

    return count(array_filter(
        $connection->getQueryLog(),
        static fn (array $entry): bool => preg_match('/from\s+[`"]' . preg_quote($table, '/') . '[`"]/i', (string) $entry['query']) === 1,
    ));
}

function rowAbilities(): RowAbilities
{
    return new RowAbilities(app(AuthorizationService::class));
}

it('flags each row of a page by the row acl of each operation', function (): void {
    $model = new Setting();
    $ids = rowAbilitiesSettings(4);
    $caller = rowAbilitiesCaller($model, ['select', 'update', 'delete']);
    rowAbilitiesAclAbove($model, $caller, 'update', $ids[1]);

    $answer = rowAbilities()->for($model, rowAbilitiesRequest($caller), ['update', 'delete'], $ids);

    expect($answer)->toBe([
        $ids[0] => ['update' => false, 'delete' => true],
        $ids[1] => ['update' => false, 'delete' => true],
        $ids[2] => ['update' => true, 'delete' => true],
        $ids[3] => ['update' => true, 'delete' => true],
    ]);
});

it('runs no row query for an operation the caller has no table permission for', function (): void {
    $model = new Setting();
    $ids = rowAbilitiesSettings(3);
    $caller = rowAbilitiesCaller($model, ['select']);
    $request = rowAbilitiesRequest($caller);
    $abilities = rowAbilities();
    $abilities->for($model, $request, ['update'], $ids);

    $answer = [];
    $queries = rowAbilitiesQueriesOnTable($model->getTable(), function () use ($abilities, $model, $request, $ids, &$answer): void {
        $answer = $abilities->for($model, $request, ['update'], $ids);
    });

    expect($queries)->toBe(0)
        ->and($answer)->toBe([
            $ids[0] => ['update' => false],
            $ids[1] => ['update' => false],
            $ids[2] => ['update' => false],
        ]);
});

it('runs no row query for an operation the model denies', function (): void {
    $model = new Modification();
    $caller = rowAbilitiesCaller($model, ['select', 'update', 'delete']);
    $request = rowAbilitiesRequest($caller);
    $abilities = rowAbilities();
    $abilities->for($model, $request, ['update', 'delete'], [1, 2]);

    $answer = [];
    $queries = rowAbilitiesQueriesOnTable($model->getTable(), function () use ($abilities, $model, $request, &$answer): void {
        $answer = $abilities->for($model, $request, ['update', 'delete'], [1, 2]);
    });

    expect($queries)->toBe(0)
        ->and($answer)->toBe([
            1 => ['update' => false, 'delete' => false],
            2 => ['update' => false, 'delete' => false],
        ]);
});

it('runs no row query when the operation has no row filter', function (): void {
    $model = new Setting();
    $ids = rowAbilitiesSettings(3);
    $caller = rowAbilitiesCaller($model, ['select', 'update', 'delete']);
    $request = rowAbilitiesRequest($caller);
    $abilities = rowAbilities();
    $abilities->for($model, $request, ['update', 'delete'], $ids);

    $answer = [];
    $queries = rowAbilitiesQueriesOnTable($model->getTable(), function () use ($abilities, $model, $request, $ids, &$answer): void {
        $answer = $abilities->for($model, $request, ['update', 'delete'], $ids);
    });

    expect($queries)->toBe(0)
        ->and(array_map(static fn (array $row): array => array_values($row), $answer))->toBe([
            $ids[0] => [true, true],
            $ids[1] => [true, true],
            $ids[2] => [true, true],
        ]);
});

it('costs the same number of queries for one row and for a full page', function (): void {
    $model = new Setting();
    $ids = rowAbilitiesSettings(40);
    $caller = rowAbilitiesCaller($model, ['select', 'update', 'delete']);
    rowAbilitiesAclAbove($model, $caller, 'update', $ids[10]);
    rowAbilitiesAclAbove($model, $caller, 'delete', $ids[20]);
    $request = rowAbilitiesRequest($caller);
    $abilities = rowAbilities();
    $abilities->for($model, $request, ['update', 'delete'], $ids);

    $one = rowAbilitiesQueriesOnTable($model->getTable(), function () use ($abilities, $model, $request, $ids): void {
        $abilities->for($model, $request, ['update', 'delete'], [$ids[0]]);
    });
    $page = rowAbilitiesQueriesOnTable($model->getTable(), function () use ($abilities, $model, $request, $ids): void {
        $abilities->for($model, $request, ['update', 'delete'], $ids);
    });

    expect($one)->toBe(2)->and($page)->toBe(2);
});

it('returns keys only for the requested operations', function (): void {
    $model = new Setting();
    $ids = rowAbilitiesSettings(2);
    $caller = rowAbilitiesCaller($model, ['select', 'update', 'delete']);

    $answer = rowAbilities()->for($model, rowAbilitiesRequest($caller), ['delete'], $ids);

    expect($answer)->toBe([
        $ids[0] => ['delete' => true],
        $ids[1] => ['delete' => true],
    ]);
});

it('answers an empty page with no rows and no query', function (): void {
    $model = new Setting();
    $caller = rowAbilitiesCaller($model, ['select', 'update']);

    expect(rowAbilities()->for($model, rowAbilitiesRequest($caller), ['update'], []))->toBe([]);
});

it('resolves the acl of an operation once however many rows the page holds', function (): void {
    $model = new Setting();
    $ids = rowAbilitiesSettings(5);
    $caller = rowAbilitiesCaller($model, ['select', 'update']);
    rowAbilitiesAclAbove($model, $caller, 'update', $ids[1]);
    $request = rowAbilitiesRequest($caller);

    $queries = rowAbilitiesQueriesOnTable('core_acls', function () use ($model, $request, $ids): void {
        rowAbilities()->for($model, $request, ['update'], $ids);
    });

    expect($queries)->toBe(1);
});

it('answers for keys that arrive as text', function (): void {
    $model = new Setting();
    $ids = rowAbilitiesSettings(3);
    $caller = rowAbilitiesCaller($model, ['select', 'update']);
    rowAbilitiesAclAbove($model, $caller, 'update', $ids[0]);

    $answer = rowAbilities()->for($model, rowAbilitiesRequest($caller), ['update'], array_map(strval(...), $ids));

    expect($answer)->toBe([
        $ids[0] => ['update' => false],
        $ids[1] => ['update' => true],
        $ids[2] => ['update' => true],
    ]);
});
