<?php

declare(strict_types=1);

use App\Casts\EntityType;
use App\Models\Author;
use App\Models\Entity;
use App\Models\Page;
use App\Models\Pivot\Presettable;
use App\Models\Preset;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Casts\FieldType;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Field;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User as CoreUser;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Services\DynamicContentsService;
use Laraplate\Core\Support\CrudApiExposure;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\DynamicEntities\CachedPageStubModel;
use Laraplate\Core\Tests\Stubs\DynamicEntities\SearchablePageStubModel;
use Laraplate\Core\Tests\Support\Unattended;

/*
 * The type of a content is the name of its entity, and whoever may read the content reads it: neither the `select`
 * of the entities nor the one of the presets is asked. The name is all they get: the presettable, the preset and the
 * entity stay behind their own permissions, in every answer and on the instance the answer is made from.
 */

beforeEach(function (): void {
    Cache::flush();
    DynamicContentsService::reset();
    Page::createTable();
    CrudApiExposure::enable();
    HelpersCache::setModels('active', array_values(array_unique([...models(), Page::class, SearchablePageStubModel::class, CachedPageStubModel::class])));

    // As `permission:refresh` does: the permissions exist on both guards, granted to nobody.
    foreach ([Page::class, Entity::class, Preset::class] as $model_class) {
        foreach (['select', 'history'] as $operation) {
            foreach (['web', 'api'] as $guard) {
                Permission::query()->firstOrCreate(['name' => PermissionName::forClass($model_class, $operation), 'guard_name' => $guard]);
            }
        }
    }
});

afterEach(function (): void {
    HelpersCache::clearModels();
    Page::dropTable();
});

/**
 * A page of an entity of its own, with one dynamic field.
 */
function typeread_page(string $type = 'typeread-article', string $name = 'typeread page'): Page
{
    $entity = Entity::query()->firstOrCreate(['name' => $type], ['slug' => 'secret-entity-slug-' . $type, 'type' => EntityType::Pages]);
    $presettable = Presettable::query()->where('entity_id', $entity->id)->first();

    if (! $presettable instanceof Presettable) {
        $preset = Preset::query()->create(['entity_id' => $entity->id, 'name' => 'secret-preset-' . $type]);
        $field = Field::query()->firstOrCreate(['name' => 'typeread_headline'], ['type' => FieldType::Text, 'options' => new stdClass()]);
        $preset->fields()->attach($field->id, ['is_required' => false, 'order_column' => 0, 'default' => null]);
        $presettable = $preset->createFieldsVersion();
    }

    return Page::query()->create([
        'entity_id' => $entity->id,
        'presettable_id' => $presettable->id,
        'name' => $name,
        'components' => ['typeread_headline' => 'headline of ' . $name],
    ]);
}

/**
 * A user whose `api` role holds the given operations on the given models, and nothing else.
 *
 * @param  list<class-string<Model>>  $model_classes
 * @param  list<string>  $operations
 */
function typeread_reader(array $model_classes, array $operations = ['select']): User
{
    return Unattended::run(static function () use ($model_classes, $operations): User {
        $role = Role::factory()->create(['name' => 'typeread_' . uniqid(), 'guard_name' => 'api']);

        foreach ($model_classes as $model_class) {
            foreach ($operations as $operation) {
                $role->givePermissionTo(Permission::query()->where(['name' => PermissionName::forClass($model_class, $operation), 'guard_name' => 'api'])->sole());
            }
        }

        $user = User::query()->findOrFail(CoreUser::factory()->create()->getKey());
        $user->assignRole($role);

        return $user->fresh();
    });
}

/**
 * The next requests are those of another user. The guards keep the one of the previous request, and the api request
 * left its own guard as the default.
 */
function typeread_as(User $user): void
{
    Auth::forgetGuards();
    test()->actingAs($user, 'web');
}

/**
 * A user whose `web` role may select the pages and the authors, and nothing else.
 */
function typeread_web_reader(): User
{
    $role = Role::factory()->create(['name' => 'typeread_' . uniqid(), 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::query()
        ->whereIn('name', [PermissionName::forClass(Page::class, 'select'), PermissionName::forClass(Author::class, 'select')])
        ->where('guard_name', 'web')
        ->get());

    $user = User::query()->findOrFail(CoreUser::factory()->create()->getKey());
    $user->assignRole($role);

    return $user->fresh();
}

/**
 * @param  array<string, mixed>  $query
 */
function typeread_get(string $path, array $query = []): TestResponse
{
    DynamicContentsService::reset();

    return test()->getJson('/api/v1/' . $path . ($query === [] ? '' : '?' . http_build_query($query)));
}

/**
 * The names of the entity and preset machinery an answer carries, as keys at any depth or as values.
 *
 * @return list<string>
 */
function typeread_leaks(TestResponse $response): array
{
    $leaks = [];
    $answer = (array) $response->json();

    array_walk_recursive($answer, static function (mixed $value) use (&$leaks): void {
        if (is_string($value) && str_contains($value, 'secret-')) {
            $leaks[] = $value;
        }
    });

    foreach (['presettable', 'presettable_id', 'preset', 'preset_id', 'entity', 'entity_id', 'fields_snapshot'] as $key) {
        if (str_contains((string) json_encode($answer['data'] ?? null), '"' . $key . '":')) {
            $leaks[] = $key;
        }
    }

    return $leaks;
}

/**
 * The relations left on a record and on its presettable.
 *
 * @return array{record: list<string>, presettable: list<string>}
 */
function typeread_loaded(Page $page): array
{
    $presettable = $page->relationLoaded('presettable') ? $page->getRelation('presettable') : null;

    return [
        'record' => array_keys($page->getRelations()),
        'presettable' => $presettable instanceof Presettable ? array_keys($presettable->getRelations()) : [],
    ];
}

/**
 * The queries a callback runs on the tables of the entities, the presets and the presettables.
 *
 * @param  Closure(): mixed  $callback
 * @return array{total: int, entities: int, presets: int, presettables: int}
 */
function typeread_queries(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    $from = static fn (string $table): int => count(array_filter($queries, static fn (string $query): bool => str_contains($query, 'from "' . $table . '"')));

    return ['total' => count($queries), 'entities' => $from('core_entities'), 'presets' => $from('core_presets'), 'presettables' => $from('core_presettables')];
}

/**
 * Narrows what the `api` roles of a user may select of a model to the records of the given name.
 *
 * @param  class-string<Model>  $model_class
 */
function typeread_acl(User $user, string $model_class, string $name): void
{
    $acl = new ACL();
    $acl->setSkipValidation(true);
    $acl->forceFill([
        'permission_id' => Permission::query()->where(['name' => PermissionName::forClass($model_class, 'select'), 'guard_name' => 'api'])->sole()->getKey(),
        'role_id' => $user->roles->sole()->getKey(),
        'filters' => new FiltersGroup([new Filter('name', $name, FilterOperator::Equals)]),
        'unrestricted' => false,
        'priority' => 10,
        'is_active' => true,
    ])->save();
}

/**
 * Every way a request to a route of the CRUD can name something of the content, for each name of the entity and preset
 * machinery: bare, through the accessors that stand for it, and at the end of a path.
 *
 * @return array<string, array{0: string, 1: array<string, mixed>}>
 */
function typeread_namings(): array
{
    $list = 'select/core/searchable_page_stub_models';
    $facets = 'facets/core/searchable_page_stub_models';
    $aggregate = 'aggregate/core/searchable_page_stub_models';
    $search = 'search/core/searchable_page_stub_models';
    $count = ['measures' => [['fn' => 'count']]];
    $columns = static fn (string $name, string $type): array => ['columns' => [['name' => 'name', 'type' => 'column'], ['name' => $name, 'type' => $type]]];
    $filters = static fn (string $name): array => ['filters' => [['property' => $name, 'operator' => 'ge', 'value' => 1]]];
    $namings = [];

    foreach (['presettable', 'Presettable', 'entity', 'preset', 'samePage.presettable', 'samePage.entity', 'app_pages.presettable', 'presettable.version', 'presettable.entity', 'samePage.presettable.version'] as $name) {
        // A group_by key takes no table prefix: it is refused to everybody, as a path that is not made of relations.
        if ($name !== 'app_pages.presettable') {
            $namings['group_by ' . $name] = [$list, ['group_by' => [$name]]];
            $namings['second group_by ' . $name] = [$list, ['group_by' => ['name', $name]]];
        }

        $namings['column ' . $name] = [$list, $columns($name, 'column')];
        $namings['sort ' . $name] = [$list, ['sort' => [['property' => $name, 'direction' => 'asc']]]];
        $namings['filter ' . $name] = [$list, $filters($name)];
        $namings['freshness sort ' . $name] = ['freshness/core/searchable_page_stub_models', ['sort' => [['property' => $name, 'direction' => 'asc']]]];
        $namings['search column ' . $name] = [$search, ['qs' => 'typeread', ...$columns($name, 'column')]];
        $namings['search filter ' . $name] = [$search, ['qs' => 'typeread', ...$filters($name)]];
        $namings['facet ' . $name] = [$facets, ['facet' => ['groupBy' => $name]]];
        $namings['facet field ' . $name] = [$facets, ['facet' => ['groupBy' => 'presettable_id', 'fields' => [$name]]]];
        $namings['facet label ' . $name] = [$facets, ['facet' => ['groupBy' => 'presettable_id', 'labelField' => $name, 'sort' => 'label_asc']]];
        $namings['facets filter ' . $name] = [$facets, ['columns' => ['name'], ...$filters($name)]];
    }

    foreach (['presettable', 'entity', 'preset', 'samePage.presettable', 'presettable.version'] as $name) {
        $namings['facets column ' . $name] = [$facets, ['columns' => [$name]]];
    }

    foreach (['entity', 'preset', 'samePage.entity'] as $name) {
        $namings['append ' . $name] = [$list, $columns($name, 'append')];
    }

    foreach (['presettable', 'samePage.presettable', 'presettable.entity'] as $name) {
        $namings['relation ' . $name] = [$list, ['relations' => [$name]]];
        $namings['count ' . $name] = [$list, $columns($name, 'count')];
        $namings['search relation ' . $name] = [$search, ['qs' => 'typeread', 'relations' => [$name]]];
    }

    return $namings + [
        'max presettable.version' => [$list, $columns('presettable.version', 'max')],
        'node presettable' => [$list, ['filters' => [['relation' => 'presettable', 'filters' => ['filters' => [['property' => 'version', 'operator' => 'ge', 'value' => 1]]]]]]],
        'node condition presettable' => [$list, ['filters' => [['relation' => 'samePage', 'filters' => ['filters' => [['property' => 'presettable', 'operator' => 'ge', 'value' => 1]]]]]]],
        'node condition entity' => [$list, ['filters' => [['relation' => 'samePage', 'filters' => ['filters' => [['property' => 'entity', 'operator' => 'ge', 'value' => 1]]]]]]],
        'facet relation' => [$facets, ['facet' => ['groupBy' => 'name', 'relation' => 'entitiesOfPresettable', 'fields' => ['name']]]],
        'aggregate by presettable.version' => [$aggregate, [...$count, 'group_by' => ['field' => 'presettable.version']]],
        'aggregate label presettable.version' => [$aggregate, [...$count, 'group_by' => ['field' => 'presettable_id', 'label' => 'presettable.version']]],
        'aggregate filter presettable.version' => [$aggregate, [...$count, ...$filters('presettable.version')]],
    ];
}

describe('a caller who may only select the content', function (): void {
    it('lists it with its type and its fields, and nothing else of the entity or the preset', function (): void {
        typeread_page();

        $response = $this->actingAs(typeread_reader([Page::class]))->getJson('/api/v1/select/app/pages');

        $response->assertOk()
            ->assertJsonPath('data.0.type', 'typeread-article')
            ->assertJsonPath('data.0.typeread_headline', 'headline of typeread page');
        expect(typeread_leaks($response))->toBe([]);
    });

    it('reads its detail with its type', function (): void {
        $page = typeread_page();
        $this->actingAs(typeread_reader([Page::class]));

        $response = typeread_get('detail/app/pages', ['id' => $page->id]);

        $response->assertOk()->assertJsonPath('data.type', 'typeread-article');
        expect(typeread_leaks($response))->toBe([]);
    });

    it('reads its history with its type', function (): void {
        $page = typeread_page();
        $page->versionStrategy = VersionStrategy::SNAPSHOT;
        Version::createForModel($page, [], null, VersionStrategy::SNAPSHOT);
        $this->actingAs(typeread_reader([Page::class], ['select', 'history']));

        $response = typeread_get('history/app/pages', ['id' => $page->id]);

        $response->assertOk()->assertJsonPath('data.record.type', 'typeread-article');
        expect($response->json('data.history'))->not->toBeEmpty()
            ->and(typeread_leaks($response))->toBe([]);
    });

    it('reads it as a node of the graph with its type', function (): void {
        $page = typeread_page();
        $this->actingAs(typeread_reader([Page::class]));

        $response = typeread_get('crud/graph/expand/app/pages/' . $page->id, ['node_detail' => 'full']);

        $response->assertOk()->assertJsonPath('data.nodes.0.attributes.type', 'typeread-article');
        expect(typeread_leaks($response))->toBe(['entity']);
    });

    it('reads it as a neighbour in the graph with its type', function (): void {
        $page = typeread_page();
        $neighbour = typeread_page(name: 'typeread neighbour');
        $this->actingAs(typeread_reader([Page::class]));

        $response = typeread_get('crud/graph/expand/core/searchable_page_stub_models/' . $page->id, ['node_detail' => 'full', 'relations' => ['pagesOfSamePresettable']]);

        $response->assertOk();
        expect(collect($response->json('data.nodes'))->pluck('attributes.type', 'key')->all())->toBe([$page->id => 'typeread-article', $neighbour->id => 'typeread-article'])
            ->and(typeread_leaks($response))->toBe(['entity']);
    });

    it('finds it in a search by its type, whatever the engine and the mode', function (string $driver, string $mode, array $page): void {
        config()->set('scout.driver', $driver);
        typeread_page();
        $this->actingAs(typeread_reader([Page::class]));

        $response = typeread_get('search/core/searchable_page_stub_models', ['qs' => 'typeread', 'mode' => $mode] + $page);

        $response->assertOk()->assertJsonPath('data.0.type', 'typeread-article');
        expect($response->json('data'))->toHaveCount(1)
            ->and(typeread_leaks($response))->toBe([]);
    })->with([
        'collection' => ['collection', 'basic', []],
        'collection, a page' => ['collection', 'basic', ['page' => 1, 'pagination' => 5]],
        'database' => ['database', 'basic', []],
        'database, orchestrated' => ['database', 'orchestrated', []],
    ]);

    it('is anonymous and reads the type with the public grant of the content alone', function (): void {
        $this->seed(CoreDatabaseSeeder::class);
        $guest = Role::query()->where(['name' => config('permission.roles.guest'), 'guard_name' => 'api'])->sole();
        $guest->givePermissionTo(Permission::query()->where(['name' => PermissionName::forClass(Page::class, 'select'), 'guard_name' => 'api'])->sole());
        typeread_page();

        $response = typeread_get('select/app/pages');

        $response->assertOk()->assertJsonPath('data.0.type', 'typeread-article');
        expect(typeread_leaks($response))->toBe([]);
    });

    it('reads the type with a token that carries the ability of the content alone', function (): void {
        typeread_page();
        $token = typeread_reader([Page::class, Entity::class, Preset::class])->createToken('typeread', [PermissionName::forClass(Page::class, 'select')])->plainTextToken;

        $response = $this->getJson('/api/v1/select/app/pages', ['Authorization' => 'Bearer ' . $token]);

        $response->assertOk()->assertJsonPath('data.0.type', 'typeread-article');
        expect(typeread_leaks($response))->toBe([]);
    });

    it('is refused the entity and the preset when the request names them', function (array $query): void {
        typeread_page();
        $this->actingAs(typeread_reader([Page::class]));

        typeread_get('select/app/pages', $query)->assertForbidden();
    })->with([
        'the presettable' => [['relations' => ['presettable']]],
        'the entity' => [['relations' => ['presettable.entity']]],
        'the preset' => [['relations' => ['presettable.preset']]],
        'a column of the presettable' => [['columns' => ['name', 'presettable.version']]],
        'a column of the entity' => [['columns' => ['name', 'presettable.entity.slug']]],
        'a filter on the presettable' => [['filters' => [['property' => 'presettable.version', 'operator' => 'ge', 'value' => 1]]]],
        'a filter on the entity' => [['filters' => [['property' => 'presettable.entity.name', 'operator' => 'eq', 'value' => 'typeread-article']]]],
        'a filter on the preset' => [['filters' => [['property' => 'presettable.preset.name', 'operator' => 'eq', 'value' => 'x']]]],
        'a sort on the presettable' => [['sort' => [['property' => 'presettable.version', 'direction' => 'asc']]]],
        'a sort on the entity' => [['sort' => [['property' => 'presettable.entity.name', 'direction' => 'asc']]]],
    ]);

    it('is refused every name of the entity and the preset, wherever a request can put it, with or without rows', function (string $path, array $query): void {
        $reader = typeread_reader([Page::class]);
        typeread_as($reader);
        typeread_get($path, $query)->assertForbidden();
        Auth::forgetGuards();
        typeread_page();
        typeread_as($reader);

        $response = typeread_get($path, $query);

        $response->assertForbidden();
        expect($response->getContent())->not->toContain('secret-')->not->toContain('fields_snapshot');
    })->with(typeread_namings());

    it('is anonymous and refused them as well', function (): void {
        $this->seed(CoreDatabaseSeeder::class);
        $guest = Role::query()->where(['name' => config('permission.roles.guest'), 'guard_name' => 'api'])->sole();
        $guest->givePermissionTo(Permission::query()->where(['name' => PermissionName::forClass(Page::class, 'select'), 'guard_name' => 'api'])->sole());
        typeread_page();

        typeread_get('select/app/pages', ['group_by' => ['presettable']])->assertUnauthorized();
        typeread_get('select/app/pages', ['group_by' => ['preset']])->assertUnauthorized();
        typeread_get('facets/app/pages', ['columns' => ['presettable']])->assertUnauthorized();
        typeread_get('facets/app/pages', ['facet' => ['groupBy' => 'presettable_id', 'fields' => ['presettable']]])->assertUnauthorized();
    });

    it('is refused the names in the columns of a detail and of a history', function (string $route, string $name, string $type): void {
        $page = typeread_page();
        $this->actingAs(typeread_reader([Page::class], ['select', 'history']));

        typeread_get($route . '/app/pages', ['id' => $page->id, 'columns' => [['name' => 'name', 'type' => 'column'], ['name' => $name, 'type' => $type]]])->assertForbidden();
    })->with(['detail', 'history'])->with([['presettable', 'column'], ['entity', 'column'], ['preset', 'append']]);

    it('refuses a display field of a facet that is not a readable attribute', function (string $field): void {
        typeread_page();
        $this->actingAs(typeread_reader([Page::class]));

        // PostgreSQL ends the open transaction with a query it refuses: this one is not the transaction of the test.
        DB::beginTransaction();
        $response = typeread_get('facets/app/pages', ['facet' => ['groupBy' => 'id', 'fields' => [$field]]]);
        DB::rollBack();

        $response->assertBadRequest();
    })->with(['nope', 'colour', 'type']);

    it('groups, facets, sorts and filters by the type and the columns of the content', function (): void {
        $first = typeread_page();
        typeread_page('typeread-other', 'another page');
        typeread_page('typeread-other', 'a third page');
        $this->actingAs(typeread_reader([Page::class]));
        $facets = 'facets/app/pages';

        expect(array_keys(typeread_get('select/app/pages', ['group_by' => ['type']])->assertOk()->json('data')))->toBe(['typeread-article', 'typeread-other'])
            ->and(typeread_get($facets, ['columns' => ['type']])->assertOk()->json('data.type'))->toEqualCanonicalizing([
                ['value' => 'typeread-article', 'total' => 1, 'count' => 1],
                ['value' => 'typeread-other', 'total' => 2, 'count' => 2],
            ])
            ->and(typeread_get($facets, ['facet' => ['groupBy' => 'name', 'fields' => ['id'], 'sort' => 'key_asc']])->assertOk()->json('data.values.2.attributes'))->toBe(['id' => $first->id]);
        typeread_get('select/app/pages', ['filters' => [['property' => 'entity_id', 'operator' => 'eq', 'value' => $first->entity_id]], 'sort' => [['property' => 'entity_id', 'direction' => 'desc']]])
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('has the sorts and the groups of a search ignored, as for everybody', function (): void {
        typeread_page();
        $this->actingAs(typeread_reader([Page::class]));
        $search = 'search/core/searchable_page_stub_models';
        $plain = typeread_get($search, ['qs' => 'typeread'])->assertOk()->json('data');

        expect(typeread_get($search, ['qs' => 'typeread', 'group_by' => ['presettable']])->assertOk()->json('data'))->toBe($plain)
            ->and(typeread_get($search, ['qs' => 'typeread', 'sort' => [['property' => 'presettable.version', 'direction' => 'asc']]])->assertOk()->json('data'))->toBe($plain);
    });

    it('reads the new name of a renamed entity from a cached answer', function (): void {
        $page = typeread_page();
        $reader = typeread_reader([Page::class, CachedPageStubModel::class]);
        typeread_as($reader);
        typeread_get('select/core/cached_page_stub_models')->assertOk()->assertJsonPath('data.0.type', 'typeread-article');
        expect(typeread_queries(static fn (): TestResponse => typeread_get('select/core/cached_page_stub_models')->assertOk())['entities'])->toBe(0);
        Auth::forgetGuards();

        Entity::query()->findOrFail($page->entity_id)->update(['name' => 'typeread-renamed']);

        typeread_as($reader);
        typeread_get('select/core/cached_page_stub_models')->assertOk()->assertJsonPath('data.0.type', 'typeread-renamed');
    });

    it('gets no node of the presettable, the entity or the preset from a graph that names them', function (string $relation): void {
        $page = typeread_page();
        $this->actingAs(typeread_reader([Page::class]));

        $response = typeread_get('crud/graph/expand/app/pages/' . $page->id, ['node_detail' => 'full', 'depth' => 2, 'relations' => [$relation]]);

        // A graph leaves out what the caller may not see and says so, where a list refuses the request.
        $response->assertOk()->assertJsonPath('data.graphMeta.filteredByAcl', true)->assertJsonPath('data.edges', []);
        expect($response->json('data.nodes.*.entity'))->toBe(['pages'])
            ->and($response->json('data.nodes.0.attributes'))->not->toHaveKeys(['presettable', 'presettable_id', 'entity', 'entity_id', 'preset'])
            ->and($response->getContent())->not->toContain('secret-');
    })->with(['presettable', 'presettable.entity', 'presettable.preset']);

    it('gets from a search only the records read again under its ACL', function (): void {
        config()->set('scout.driver', 'collection');
        typeread_page('typeread-article', 'typeread open');
        typeread_page('typeread-article', 'typeread withheld');
        $reader = typeread_reader([Page::class]);
        typeread_acl($reader, Page::class, 'typeread open');
        typeread_as($reader);

        $response = typeread_get('search/core/searchable_page_stub_models', ['qs' => 'typeread', 'relations' => ['samePage']]);

        $response->assertOk()->assertJsonPath('data.*.name', ['typeread open']);
        expect($response->getContent())->not->toContain('withheld')
            ->and(typeread_leaks($response))->toBe([]);
    });

    it('is found by a related name the search document holds, without being given it', function (): void {
        config()->set('scout.driver', 'collection');
        typeread_page('typeread-article', 'a page');
        $this->actingAs(typeread_reader([Page::class]));

        $response = typeread_get('search/core/searchable_page_stub_models', ['qs' => 'secret-preset-typeread-article']);

        $response->assertOk()->assertJsonPath('data.*.name', ['a page']);
        expect(typeread_leaks($response))->toBe([]);
    });

    it('is still refused a search of a content they may not select', function (): void {
        typeread_page();
        $this->actingAs(typeread_reader([Entity::class, Preset::class]));

        typeread_get('search/core/searchable_page_stub_models', ['qs' => 'typeread'])->assertForbidden();
    });
});

describe('a caller who may also select the entity and the preset', function (): void {
    it('gets the same answer, and the relations when it names them', function (): void {
        typeread_page();
        $this->actingAs(typeread_reader([Page::class]));
        $plain = typeread_get('select/app/pages')->assertOk()->json('data');

        typeread_as(typeread_reader([Page::class, Entity::class, Preset::class]));

        expect(typeread_get('select/app/pages')->assertOk()->json('data'))->toBe($plain);
        typeread_get('select/app/pages', ['relations' => ['presettable.entity', 'presettable.preset']])->assertOk()->assertJsonPath('data.0.type', 'typeread-article');
        typeread_get('select/app/pages', ['filters' => [['property' => 'presettable.entity.name', 'operator' => 'eq', 'value' => 'typeread-article']]])
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('reads no type of an entity that is not active, as a caller who may not', function (): void {
        $page = typeread_page();
        Entity::query()->where('name', 'typeread-article')->sole()->update(['is_active' => false]);

        foreach ([[Page::class], [Page::class, Entity::class, Preset::class]] as $model_classes) {
            typeread_as(typeread_reader($model_classes));

            typeread_get('detail/app/pages', ['id' => $page->id])->assertOk()->assertJsonPath('data.type', null);
        }
    });
});

describe('a caller whose ACL hides the entity', function (): void {
    it('reads no type of the content, and is given nothing of the entity', function (): void {
        typeread_page('typeread-open', 'open page');
        $hidden = typeread_page('secret-hidden', 'hidden page');
        $reader = typeread_reader([Page::class, Entity::class, Preset::class]);
        typeread_acl($reader, Entity::class, 'typeread-open');
        typeread_as($reader);

        expect(typeread_get('select/app/pages')->assertOk()->json('data.*.type'))->toBe(['typeread-open', null]);
        typeread_get('detail/app/pages', ['id' => $hidden->id])->assertOk()->assertJsonPath('data.type', null);

        // A group key that is a relation is loaded under the ACL too.
        foreach (['app/pages' => 'entity', 'core/searchable_page_stub_models' => 'entitiesOfPresettable'] as $entity => $key) {
            $grouped = typeread_get('select/' . $entity, ['group_by' => [$key]])->assertOk();

            expect($grouped->json('data'))->toHaveCount(2)
                ->and($grouped->getContent())->toContain('secret-entity-slug-typeread-open')->not->toContain('secret-hidden');
        }
    });

    it('gets the node of a graph without the type', function (): void {
        $hidden = typeread_page('secret-hidden', 'hidden page');
        $reader = typeread_reader([Page::class, Entity::class, Preset::class]);
        typeread_acl($reader, Entity::class, 'typeread-open');
        typeread_as($reader);

        foreach (['app/pages/' . $hidden->id => [], 'core/searchable_page_stub_models/' . $hidden->id => ['relations' => ['pagesOfSamePresettable']]] as $node => $query) {
            $response = typeread_get('crud/graph/expand/' . $node, ['node_detail' => 'full', ...$query]);

            $response->assertOk()->assertJsonPath('data.nodes.0.attributes.type', null);
            expect($response->getContent())->not->toContain('secret-hidden');
        }
    });
});

describe('the type on the instance', function (): void {
    it('leaves on the record and on its presettable the relations they had', function (): void {
        $id = typeread_page()->id;
        $page = Page::query()->with(['presettable' => static fn (BelongsTo $query): BelongsTo => $query->without(['preset', 'entity'])])->findOrFail($id);
        $before = typeread_loaded($page);

        expect($before)->toBe(['record' => ['presettable'], 'presettable' => []])
            ->and($page->toArray()['type'])->toBe('typeread-article')
            ->and(typeread_loaded($page))->toBe($before)
            ->and($page->makeVisible(['presettable'])->toArray()['presettable'])->not->toHaveKeys(['entity', 'preset']);
    });

    it('loads the presettable alone when it was not loaded', function (): void {
        $id = typeread_page()->id;
        Auth::login(typeread_web_reader());
        $page = Page::query()->without('presettable')->findOrFail($id);

        expect($page->type)->toBe('typeread-article')
            ->and(typeread_loaded($page))->toBe(['record' => ['presettable'], 'presettable' => []]);
    });

    it('is the name of the entity already loaded, without a query', function (): void {
        $page = Page::query()->findOrFail(typeread_page()->id);

        expect($page->presettable->relationLoaded('entity'))->toBeTrue()
            ->and(typeread_queries(static fn (): ?string => $page->type)['total'])->toBe(0)
            ->and($page->type)->toBe('typeread-article');
    });

    it('follows a rename of the entity within the request', function (): void {
        $page = typeread_page();
        $presettable = Presettable::query()->without(['preset', 'entity'])->findOrFail($page->presettable_id);
        $page->setRelation('presettable', $presettable);

        expect($page->type)->toBe('typeread-article');

        Entity::query()->findOrFail($page->entity_id)->update(['name' => 'typeread-renamed']);

        expect($page->type)->toBe('typeread-renamed');
    });

    it('reads the name again after a rename that was rolled back', function (): void {
        $page = typeread_page();
        $page->setRelation('presettable', Presettable::query()->without(['preset', 'entity'])->findOrFail($page->presettable_id));

        try {
            DB::transaction(static function () use ($page): never {
                Entity::query()->findOrFail($page->entity_id)->update(['name' => 'typeread-renamed']);
                expect($page->type)->toBe('typeread-renamed');

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
            expect($page->type)->toBe('typeread-article');
        }
    });

    it('reads the names of each connection apart', function (): void {
        $page = typeread_page();
        $presettable = Presettable::query()->without(['preset', 'entity'])->findOrFail($page->presettable_id);
        config()->set('database.connections.typeread_other', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        Schema::connection('typeread_other')->create('core_entities', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('type');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_deleted')->default(false);
            $table->timestamp('deleted_at')->nullable();
        });
        DB::connection('typeread_other')->table('core_entities')->insert(['id' => $page->entity_id, 'name' => 'typeread-elsewhere', 'type' => EntityType::Pages->value]);
        $service = DynamicContentsService::getInstance();

        expect($service->entityName($presettable))->toBe('typeread-article')
            ->and($service->entityName((clone $presettable)->setConnection('typeread_other')))->toBe('typeread-elsewhere')
            ->and($service->entityName($presettable))->toBe('typeread-article');
    });

    it('reads the names once, also when no entity is active', function (): void {
        $pages = array_map(static fn (int $number): Page => typeread_page('typeread-' . $number), range(1, 3));
        Entity::query()->get()->each(static fn (Entity $entity): bool => $entity->update(['is_active' => false]));
        $ids = array_map(static fn (Page $page): int => $page->id, $pages);
        $read = Page::query()
            ->with(['presettable' => static fn (BelongsTo $query): BelongsTo => $query->without(['preset', 'entity'])])
            ->findMany($ids);

        expect(typeread_queries(static fn (): array => $read->map(static fn (Page $page): ?string => $page->type)->all())['entities'])->toBe(1)
            ->and($read->first()->type)->toBeNull();
    });

    it('does not query the preset for a value whose field left it', function (): void {
        Author::createTables();

        try {
            $entity = Entity::query()->create(['name' => 'typeread-author', 'slug' => 'typeread-author', 'type' => EntityType::Authors]);
            $preset = Preset::query()->create(['entity_id' => $entity->id, 'name' => 'secret-preset-author']);
            $field = Field::query()->create(['name' => 'typeread_bio', 'type' => FieldType::Text, 'options' => new stdClass()]);
            $field->is_translatable = true;
            $field->save();
            $preset->fields()->attach($field->id, ['is_required' => false, 'order_column' => 0, 'default' => null]);
            $author = Author::query()->create(['entity_id' => $entity->id, 'presettable_id' => $preset->createFieldsVersion()->id, 'name' => 'typeread author']);
            $author->setTranslation((string) config('app.locale'), ['components' => []]);
            DB::table(Author::TRANSLATIONS_TABLE)->update(['components' => json_encode(['typeread_bio' => 'a bio', 'typeread_gone' => 'left over'])]);

            Permission::query()->firstOrCreate(['name' => PermissionName::forClass(Author::class, 'select'), 'guard_name' => 'web']);
            Auth::login(typeread_web_reader());
            $read = Author::query()
                ->with(['presettable' => static fn (BelongsTo $query): BelongsTo => $query->without(['preset', 'entity'])])
                ->findOrFail($author->id);

            expect($read->toArray())->toMatchArray(['type' => 'typeread-author', 'typeread_bio' => 'a bio'])->not->toHaveKey('typeread_gone')
                ->and(typeread_queries(static fn (): array => $read->toArray())['presets'])->toBe(0)
                ->and(array_keys($read->presettable->getRelations()))->toBe([]);
        } finally {
            Author::dropTables();
        }
    });
});

it('runs as many queries for fifty contents of ten entities as for one content', function (string $path): void {
    typeread_page('typeread-0');
    $this->actingAs(typeread_reader([Page::class]));
    typeread_get($path, ['pagination' => 100, 'qs' => 'typeread'])->assertOk();

    $one = typeread_queries(static fn (): TestResponse => typeread_get($path, ['pagination' => 100, 'qs' => 'typeread'])->assertOk()->assertJsonCount(1, 'data'));

    Auth::forgetGuards();

    foreach (range(1, 49) as $number) {
        typeread_page('typeread-' . $number % 10, 'typeread page ' . $number);
    }

    typeread_as(typeread_reader([Page::class]));
    typeread_get($path, ['pagination' => 100, 'qs' => 'typeread'])->assertOk();

    $fifty = typeread_queries(static fn (): TestResponse => typeread_get($path, ['pagination' => 100, 'qs' => 'typeread'])->assertOk()->assertJsonCount(50, 'data'));

    expect($fifty)->toBe($one)
        ->and($fifty['entities'])->toBe(1);
})->with(['list' => 'select/app/pages']);
