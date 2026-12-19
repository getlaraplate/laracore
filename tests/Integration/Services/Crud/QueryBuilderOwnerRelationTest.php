<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Casts\Column;
use Laraplate\Core\Casts\ColumnType;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Casts\ListRequestData;
use Laraplate\Core\Casts\Sort;
use Laraplate\Core\Casts\SortDirection;
use Laraplate\Core\Casts\WhereClause;
use Laraplate\Core\Inspector\SchemaInspector;
use Laraplate\Core\Models\License;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Crud\QueryBuilder;
use Laraplate\Core\Tests\Fixtures\QueryBuilderOwner;
use Laraplate\Core\Tests\Stubs\Crud\GloballyOrderedUserStub;

/**
 * @param  array<int,Column>  $columns
 * @param  array<int,string|array{name:string}>  $relations
 * @param  array<int,Sort>  $sort
 */
function qb_fullcov_list_data(array $columns, array $relations = [], array $sort = [], ?FiltersGroup $filters = null): ListRequestData
{
    $ref = new ReflectionClass(ListRequestData::class);

    /** @var ListRequestData $data */
    $data = $ref->newInstanceWithoutConstructor();

    $set = function (object $obj, string $prop, mixed $value): void {
        $p = new ReflectionProperty($obj, $prop);
        $p->setAccessible(true);
        $p->setValue($obj, $value);
    };

    $set($data, 'columns', $columns);
    $set($data, 'relations', $relations);
    $set($data, 'sort', $sort);
    $set($data, 'filters', $filters);

    return $data;
}

it('prepareQuery stacks multiple aggregates on the same relation key', function (): void {
    $query = User::query();
    $request_data = qb_fullcov_list_data(
        columns: [
            new Column('users.username', ColumnType::Column),
            new Column('users.roles.id', ColumnType::Sum),
            new Column('users.roles.id', ColumnType::Avg),
        ],
        relations: ['roles'],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    $sql = mb_strtolower($query->toSql());

    expect($sql)->toContain('sum');
    expect($sql)->toContain('avg');
});

it('prepareQuery stacks multiple column selections on the same relation', function (): void {
    $query = User::query();
    $request_data = qb_fullcov_list_data(
        columns: [
            new Column('users.username', ColumnType::Column),
            new Column('users.roles.name', ColumnType::Column),
            new Column('users.roles.guard_name', ColumnType::Column),
        ],
        relations: ['roles'],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    expect($query->getEagerLoads())->toHaveKey('roles');
});

it('prepareQuery applies nested relation count aggregate inside eager role callback', function (): void {
    $query = User::query();
    $request_data = qb_fullcov_list_data(
        columns: [
            new Column('users.username', ColumnType::Column),
            new Column('users.roles.name', ColumnType::Column),
            new Column('users.roles.permissions.id', ColumnType::Count),
        ],
        relations: ['roles'],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    $user = User::factory()->create();
    $relation = $user->roles();
    $query->getEagerLoads()['roles']($relation);

    $sql = mb_strtolower($relation->getQuery()->toSql());

    expect($sql)->toContain('permissions');
    expect($sql)->toContain('count');
});

it('extractRelationFilters walks nested filter groups and skips main-entity-only properties', function (): void {
    $query = User::query();
    $request_data = qb_fullcov_list_data(
        columns: [
            new Column('users.username', ColumnType::Column),
            new Column('users.roles.name', ColumnType::Column),
        ],
        relations: ['roles'],
        filters: new FiltersGroup([
            new FiltersGroup([
                new Filter('users.username', 'alpha', FilterOperator::Equals),
                new Filter('roles.name', 'sales', FilterOperator::Equals),
            ], WhereClause::And),
            new Filter('id', 1, FilterOperator::Great),
        ]),
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    expect($query->getEagerLoads())->toHaveKey('roles');
});

it('prepareQuery applies sort branches for main column orderBy, relation method skip, and single-segment relation path', function (): void {
    $query = User::query();
    $request_data = qb_fullcov_list_data(
        columns: [new Column('users.id', ColumnType::Column)],
        relations: [],
        sort: [
            new Sort('username', SortDirection::Asc),
            new Sort('roles', SortDirection::Desc),
        ],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    expect($query->getQuery()->orders)->not->toBeEmpty();
});

it('prepareQuery skips relation sort when stripped sort path has no relation segment', function (): void {
    if (! Schema::hasTable('cov_a')) {
        Schema::create('cov_a', function (Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->timestamps();
        });
    }

    SchemaInspector::getInstance()->clearAll();

    $model = new class extends Model
    {
        protected $table = 'cov_a';

        protected $guarded = [];
    };

    $model->newQuery()->create([]);

    $query = $model->newQuery();
    $request_data = qb_fullcov_list_data(
        columns: [new Column('cov_a.id', ColumnType::Column)],
        relations: [],
        sort: [new Sort('xcov_a.ky', SortDirection::Asc)],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    // The ignored sort adds nothing; only the primary key tiebreak that ends every list is left.
    expect(array_column($query->applyScopes()->getQuery()->orders ?? [], 'column'))->toBe(['cov_a.id']);
});

it('prepareQuery owner relation uses crudComputedDependencies merge and nested with()', function (): void {
    if (! Schema::hasTable('qb_cov_items')) {
        Schema::create('qb_cov_items', function (Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable()->index();
            $table->timestamps();
        });
    }

    SchemaInspector::getInstance()->clearAll();

    $item_model = new class extends Model
    {
        protected $table = 'qb_cov_items';

        protected $guarded = [];

        public function owner(): BelongsTo
        {
            return $this->belongsTo(QueryBuilderOwner::class, 'owner_id');
        }
    };

    $owner = User::factory()->create(['username' => 'cov_owner', 'name' => 'Cov Owner']);
    License::factory()->create();
    $owner->forceFill(['license_id' => License::query()->firstOrFail()->getKey()])->save();

    $item_model->newQuery()->create([
        'title' => 'row',
        'owner_id' => $owner->getKey(),
    ]);

    $query = $item_model->newQuery();
    $request_data = qb_fullcov_list_data(
        columns: [
            new Column('qb_cov_items.title', ColumnType::Column),
            new Column('qb_cov_items.owner.username', ColumnType::Column),
            new Column('qb_cov_items.owner.nick', ColumnType::Append),
        ],
        relations: ['owner'],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    $withs = $query->getEagerLoads();
    expect($withs)->toHaveKey('owner');

    $item = $item_model->newQuery()->firstOrFail();
    $owner_relation = $item->owner();
    $withs['owner']($owner_relation);

    $eager = $owner_relation->getEagerLoads();
    expect($eager)->toHaveKey('license');
});

it('prepareQuery drops owner relation column list when append has no crudComputedDependencies entry', function (): void {
    if (! Schema::hasTable('qb_cov_items')) {
        Schema::create('qb_cov_items', function (Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->string('title')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable()->index();
            $table->timestamps();
        });
    }

    SchemaInspector::getInstance()->clearAll();

    $item_model = new class extends Model
    {
        protected $table = 'qb_cov_items';

        protected $guarded = [];

        public function owner(): BelongsTo
        {
            return $this->belongsTo(QueryBuilderOwner::class, 'owner_id');
        }
    };

    $owner = User::factory()->create(['username' => 'cov_force_all', 'name' => 'Cov']);
    License::factory()->create();
    $owner->forceFill(['license_id' => License::query()->firstOrFail()->getKey()])->save();

    $item_model->newQuery()->create([
        'title' => 'row',
        'owner_id' => $owner->getKey(),
    ]);

    $query = $item_model->newQuery();
    $request_data = qb_fullcov_list_data(
        columns: [
            new Column('qb_cov_items.title', ColumnType::Column),
            new Column('qb_cov_items.owner.username', ColumnType::Column),
            new Column('qb_cov_items.owner.orphan_append', ColumnType::Append),
        ],
        relations: ['owner'],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    expect($query->getEagerLoads())->toHaveKey('owner');

    $item = $item_model->newQuery()->firstOrFail();
    $query->getEagerLoads()['owner']($item->owner());
});

it('resolveComputedDependencies forces select-all when a dependency key is missing', function (): void {
    if (! Schema::hasTable('qb_cov_dep')) {
        Schema::create('qb_cov_dep', function (Illuminate\Database\Schema\Blueprint $table): void {
            $table->id();
            $table->string('label')->nullable();
            $table->timestamps();
        });
    }

    SchemaInspector::getInstance()->clearAll();

    $model = new class extends Model
    {
        protected $table = 'qb_cov_dep';

        protected $guarded = [];

        public function getKnownAttribute(): string
        {
            return (string) $this->label;
        }

        /**
         * @return array<string, array{columns: array<int, string>}>
         */
        public function crudComputedDependencies(): array
        {
            return [
                'known' => ['columns' => ['label']],
            ];
        }
    };

    $model->newQuery()->create(['label' => 'x']);

    $query = $model->newQuery();
    $request_data = qb_fullcov_list_data([
        new Column('qb_cov_dep.label', ColumnType::Column),
        new Column('qb_cov_dep.known', ColumnType::Append),
        new Column('qb_cov_dep.missing_append', ColumnType::Append),
    ]);

    (new QueryBuilder())->prepareQuery($query, $request_data);

    /** @var array<int, string>|null $selected */
    $selected = $query->getQuery()->columns;

    expect($selected)->not->toBeNull();
    expect($selected)->toContain('qb_cov_dep.*');
});

it('exercises QueryBuilder private helpers via reflection for remaining branches', function (): void {
    $qb = new QueryBuilder();
    $ref = new ReflectionClass($qb);

    $apply_columns = $ref->getMethod('applyColumnsToSelect');
    $apply_columns->setAccessible(true);

    $user = User::factory()->create();
    $relation = $user->roles();
    $relation_columns = [new Column('id', ColumnType::Sum)];
    $apply_columns->invokeArgs($qb, [$relation, &$relation_columns]);

    $apply_agg = $ref->getMethod('applyAggregatesToQuery');
    $apply_agg->setAccessible(true);
    $agg = ['other_relation.sum' => [new Column('id', ColumnType::Sum)]];
    $apply_agg->invokeArgs($qb, [$relation, &$agg, 'roles']);
    expect($agg)->toHaveKey('other_relation.sum');

    $apply_appends = $ref->getMethod('applyModelAppends');
    $apply_appends->setAccessible(true);
    $apply_appends->invoke($qb, $user, []);

    $merge = $ref->getMethod('mergeComputedDependencies');
    $merge->setAccessible(true);
    $rel_cols = ['roles' => [new Column('name', ColumnType::Column)]];
    $merge->invokeArgs($qb, [&$rel_cols, 'roles', ['name', 'guard_name']]);
    expect(count($rel_cols['roles']))->toBe(2);

    $rel_cols_dup = ['roles' => [new Column('name', ColumnType::Column)]];
    $merge->invokeArgs($qb, [&$rel_cols_dup, 'roles', ['name']]);
    expect(count($rel_cols_dup['roles']))->toBe(1);

    $merge->invokeArgs($qb, [&$rel_cols_dup, 'new_rel', ['id']]);
    expect($rel_cols_dup)->toHaveKey('new_rel');

    $extract_computed = $ref->getMethod('extractComputedColumns');
    $extract_computed->setAccessible(true);
    $computed = $extract_computed->invoke($qb, 'users', [
        new Column('users.roles.fake_append', ColumnType::Append),
    ]);
    expect($computed['relations']['roles']['append'])->toContain('fake_append');

    $add_fk = $ref->getMethod('addForeignKeysToSelectedColumns');
    $add_fk->setAccessible(true);
    $main = new User();
    $prefilled = ['id', 'username', 'license_id'];
    $add_fk->invokeArgs($qb, [User::query(), &$prefilled, $main, 'users', false]);
    $count_after_first = count($prefilled);
    $add_fk->invokeArgs($qb, [User::query(), &$prefilled, $main, 'users', false]);
    expect(count($prefilled))->toBe($count_after_first);

    $extract_for_relation = $ref->getMethod('extractFiltersForRelation');
    $extract_for_relation->setAccessible(true);
    $user_for_filter = User::factory()->create();
    $only_main_filter = new FiltersGroup([
        new Filter('users.username', 'x', FilterOperator::Equals),
    ], WhereClause::And);
    expect($extract_for_relation->invoke($qb, $user_for_filter, $only_main_filter, 'roles'))->toBeNull();
});

it('keeps the order of a global scope ahead of the primary key on an unsorted list', function (): void {
    $query = (new GloballyOrderedUserStub())->newQuery();
    $request_data = qb_fullcov_list_data(columns: [new Column('users.id', ColumnType::Column)]);

    (new QueryBuilder())->prepareQuery($query, $request_data);

    expect($query->toSql())->toEndWith('order by "users"."username" desc, "users"."id" asc');
});

it('puts the order of a global scope between the requested sort and the primary key', function (): void {
    $query = (new GloballyOrderedUserStub())->newQuery();
    $request_data = qb_fullcov_list_data(
        columns: [new Column('users.id', ColumnType::Column)],
        sort: [new Sort('name', SortDirection::Asc)],
    );

    (new QueryBuilder())->prepareQuery($query, $request_data);

    expect($query->toSql())->toEndWith('order by "name" asc, "users"."username" desc, "users"."id" asc');
});
