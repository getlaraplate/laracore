<?php

declare(strict_types=1);

use App\Models\TaggedNote;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Routes;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Cache\Labels\ArrayLabelIndex;
use Laraplate\Core\Cache\Labels\CacheLabel;
use Laraplate\Core\Casts\Filter;
use Laraplate\Core\Casts\FilterOperator;
use Laraplate\Core\Casts\FiltersGroup;
use Laraplate\Core\Casts\ListRequestData;
use Laraplate\Core\Contracts\ICacheLabelIndex;
use Laraplate\Core\Contracts\IModuleNamespaceResolver;
use Laraplate\Core\Contracts\RestrictsCrudWrites;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Exceptions\CrudWriteNotAllowedException;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Http\Controllers\CrudController;
use Laraplate\Core\Http\Requests\ListRequest;
use Laraplate\Core\Models\ACL;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Pivot\Taggable;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Crud\Cache\CrudCacheDependencyResolver;
use Laraplate\Core\Services\Crud\DomainActionRegistry;
use Laraplate\Core\Services\DynamicEntityService;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;
use Laraplate\Core\Tests\Stubs\ModuleTags\TaggedRecord;
use Laraplate\Core\Versioning\VersionStrategyCache;
use Spatie\Permission\PermissionRegistrar;

/*
 * `{module}/tags` answers with the tags of Core attached to the records of that module, and only reads them;
 * `core/tags` is the full list and the one place where tags are written.
 */

beforeEach(function (): void {
    TaggedNote::createTable();
    HelpersCache::setModels('active', [...models(), TaggedNote::class]);
    DynamicEntityService::reset();

    $superadmin = User::factory()->create();
    $superadmin->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));
    $this->actingAs($superadmin);

    $this->note = TaggedNote::query()->create(['title' => 'Jazz']);
    $this->used = Tag::factory()->create(['type' => 'genre']);
    $this->unused = Tag::factory()->create(['type' => 'mood']);
    $this->note->tags()->attach($this->used->id);
});

afterEach(function (): void {
    HelpersCache::clearModels();
    DynamicEntityService::reset();
    VersionStrategyCache::flush();
    TaggedNote::dropTable();
});

/**
 * @param  array<string, mixed>  $query
 */
function moduleTagsGet(string $operation, string $module, array $query = []): TestResponse
{
    return test()->getJson(route('core.crud.' . $operation, ['module' => $module, 'entity' => 'tags']) . '?' . http_build_query($query));
}

/**
 * @param  array<string, mixed>  $query
 * @return list<int>
 */
function moduleTagsIds(string $module, array $query = []): array
{
    return collect(moduleTagsGet('list', $module, $query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
}

/**
 * @param  array<int|string, mixed>  $body
 */
function moduleTagsWrite(string $method, string $operation, string $module, array $body): TestResponse
{
    return test()->json($method, route('core.crud.' . $operation, ['module' => $module, 'entity' => 'tags']), $body);
}

/**
 * Logs in a user whose role holds the given operations on the tags, its select narrowed to the types other than
 * `$hidden_type` when one is given.
 *
 * @param  list<string>  $operations
 */
function moduleTagsCaller(array $operations, ?string $hidden_type = null): void
{
    $role = Role::factory()->create(['name' => 'module_tags_' . uniqid(), 'guard_name' => 'web']);

    foreach ($operations as $operation) {
        $permission = Permission::findOrCreate(PermissionName::forClass(Tag::class, $operation), 'web');
        $role->givePermissionTo($permission);

        if ($hidden_type !== null && $operation === 'select') {
            $acl = new ACL;
            $acl->setSkipValidation(true);
            $acl->forceFill([
                'permission_id' => $permission->id,
                'role_id' => $role->id,
                'filters' => new FiltersGroup([new Filter('type', $hidden_type, FilterOperator::NotEquals)]),
                'unrestricted' => false,
                'priority' => 10,
                'is_active' => true,
            ]);
            $acl->save();
        }
    }

    $caller = User::factory()->create();
    $caller->assignRole($role);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    test()->flushSession()->actingAs($caller->fresh());
}

/**
 * Keeps the versions of the tags, off by default, so that a tag has a history and can be reverted.
 */
function moduleTagsKeepVersions(): void
{
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'versioning.strategy.' . CoreTables::Tags->value,
        'type' => 'json',
        'value' => VersionStrategy::DIFF->value,
        'choices' => [false, ...VersionStrategy::cases()],
        'group_name' => 'versioning',
    ]);
    app(PerModelSettingResolver::class)->flush();
    VersionStrategyCache::flush();
}

/**
 * Adds a second module, `Blog`, with a record that carries the given tag.
 */
function moduleTagsAddBlog(Tag $tag): void
{
    app()->instance(IModuleNamespaceResolver::class, new FakeModuleNamespaceResolver(
        ['Blog' => 'Laraplate\\Core\\Tests\\Stubs\\ModuleTags'],
        fallback: app(IModuleNamespaceResolver::class),
    ));
    HelpersCache::setModels('active', [...models(), TaggedRecord::class]);
    Taggable::query()->insert(['tag_id' => $tag->id, 'taggable_type' => new TaggedRecord()->getMorphClass(), 'taggable_id' => 1]);
}

// Reads

it('lists only the tags attached to the records of the module', function (): void {
    expect(moduleTagsIds('app'))->toBe([$this->used->id])
        ->and(moduleTagsIds('core'))->toBe([$this->used->id, $this->unused->id]);
});

it('answers the singular name of the entity in the same way', function (): void {
    $ids = $this->getJson(route('core.crud.list', ['module' => 'app', 'entity' => 'tag']))->assertOk()->json('data.*.id');

    expect($ids)->toBe([$this->used->id]);
});

it('lists a tag once however many records carry it', function (): void {
    TaggedNote::query()->create(['title' => 'Blues'])->tags()->attach($this->used->id);

    expect(moduleTagsIds('app'))->toBe([$this->used->id]);
});

it('counts and pages only the tags of the module', function (): void {
    moduleTagsGet('list', 'app', ['page' => 1, 'pagination' => 1, 'totals' => 1])->assertOk()->assertJsonPath('meta.totalRecords', 1)->assertJsonPath('data.0.id', $this->used->id);
    moduleTagsGet('list', 'core', ['page' => 1, 'pagination' => 1, 'totals' => 1])->assertOk()->assertJsonPath('meta.totalRecords', 2);
});

it('keeps the limit beside filters joined by or', function (): void {
    $filters = ['operator' => 'or', 'filters' => [
        ['property' => 'id', 'operator' => '=', 'value' => $this->used->id],
        ['property' => 'id', 'operator' => '=', 'value' => $this->unused->id],
    ]];

    expect(moduleTagsIds('app', ['filters' => $filters]))->toBe([$this->used->id])
        ->and(moduleTagsIds('core', ['filters' => $filters]))->toBe([$this->used->id, $this->unused->id]);
});

it('loads the relations of the tags of the module', function (): void {
    $rows = moduleTagsGet('list', 'app', ['relations' => ['translations']])->assertOk()->json('data');

    expect($rows)->toHaveCount(1)
        ->and(collect($rows[0]['translations'])->pluck('tag_id')->unique()->all())->toBe([$this->used->id]);
});

it('does not show the detail of a tag the module does not use', function (): void {
    moduleTagsGet('detail', 'app', ['id' => $this->unused->id])->assertNotFound();
    moduleTagsGet('detail', 'app', ['id' => $this->used->id])->assertOk()->assertJsonPath('data.id', $this->used->id);
    moduleTagsGet('detail', 'core', ['id' => $this->unused->id])->assertOk()->assertJsonPath('data.id', $this->unused->id);
});

it('does not show the history of a tag the module does not use', function (): void {
    moduleTagsKeepVersions();

    moduleTagsGet('history', 'app', ['id' => $this->unused->id])->assertNotFound();
    moduleTagsGet('history', 'app', ['id' => $this->used->id])->assertOk()->assertJsonPath('data.record.id', $this->used->id);
    moduleTagsGet('history', 'core', ['id' => $this->unused->id])->assertOk();
});

it('says gone of a tag the module does not use when a client checks its snapshot', function (): void {
    $response = moduleTagsGet('freshness', 'app', ['check_ids' => [$this->used->id, $this->unused->id]])->assertOk();

    expect($response->json('data.total'))->toBe(1)
        ->and(collect($response->json('data.items'))->pluck('id')->all())->toBe([$this->used->id])
        ->and(collect($response->json('data.presence'))->pluck('status', 'id')->all())->toBe([$this->used->id => 'on_page', $this->unused->id => 'gone']);
});

it('counts only the tags of the module in facets and aggregates', function (): void {
    $facet_types = static fn (string $module): array => collect(moduleTagsGet('facets', $module, ['columns' => ['type']])->assertOk()->json('data.type'))->pluck('total', 'value')->sortKeys()->all();
    $facet_page = static fn (string $module): array => collect(moduleTagsGet('facets', $module, ['facet' => ['groupBy' => 'type']])->assertOk()->json('data.values'))->pluck('total', 'key')->sortKeys()->all();
    $total = static fn (string $module): int => (int) moduleTagsGet('aggregate', $module, ['measures' => [['fn' => 'count']]])->assertOk()->json('data.total.count');

    expect($facet_types('app'))->toBe(['genre' => 1])
        ->and($facet_types('core'))->toBe(['genre' => 1, 'mood' => 1])
        ->and($facet_page('app'))->toBe(['genre' => 1])
        ->and($facet_page('core'))->toBe(['genre' => 1, 'mood' => 1])
        ->and($total('app'))->toBe(1)
        ->and($total('core'))->toBe(2);
});

it('groups an aggregate over the tags of the module only', function (): void {
    $groups = moduleTagsGet('aggregate', 'app', ['measures' => [['fn' => 'count']], 'group_by' => ['field' => 'type']])->assertOk()->json('data');

    expect(json_encode($groups))->toContain('genre')->not->toContain('mood');
});

it('does not open the graph of a tag the module does not use', function (): void {
    $graph = fn (string $operation, string $module, Tag $tag): TestResponse => $this->getJson(route('core.crud.graph.' . $operation, ['module' => $module, 'entity' => 'tags', 'id' => $tag->id]));

    foreach (['expand', 'stats'] as $operation) {
        $graph($operation, 'app', $this->unused)->assertNotFound();
        $graph($operation, 'app', $this->used)->assertOk();
        $graph($operation, 'core', $this->unused)->assertOk();
    }
});

it('hands no tag the module does not use to an action of a module', function (): void {
    $seen = [];
    app(DomainActionRegistry::class)->register(Tag::class, 'inspect_tag', function (Tag $tag) use (&$seen): array {
        $seen[] = $tag->id;

        return [];
    });
    $act = fn (string $module, Tag $tag): TestResponse => $this->postJson(route('core.crud.domain-action', ['action' => 'inspect_tag', 'module' => $module, 'entity' => 'tags']), ['id' => $tag->id]);

    $act('app', $this->unused)->assertNotFound();
    $act('core', $this->unused);

    expect($seen)->toBe([$this->unused->id]);
});

it('has no search and no tree, as the full list', function (string $module): void {
    moduleTagsGet('search', $module, ['qs' => 'a'])->assertBadRequest();
    moduleTagsGet('tree', $module)->assertBadRequest();
})->with(['app', 'core']);

it('keeps in the list the tags of a record in the bin, and drops them when it is gone for good', function (): void {
    $this->note->delete();
    $in_the_bin = moduleTagsIds('app');
    $this->note->forceDelete();

    expect($in_the_bin)->toBe([$this->used->id])
        ->and(moduleTagsIds('app'))->toBe([]);
});

it('hides a tag in the bin from both addresses', function (): void {
    $this->used->delete();

    expect(moduleTagsIds('app'))->toBe([])
        ->and(moduleTagsIds('core'))->toBe([$this->unused->id]);
});

it('reads the links under the morph name of the model', function (): void {
    $morph_map = Relation::morphMap();
    Relation::morphMap(['note' => TaggedNote::class]);

    try {
        $this->note->tags()->attach($this->unused->id);

        expect(moduleTagsIds('app'))->toBe([$this->unused->id]);
    } finally {
        Relation::morphMap($morph_map, false);
    }
});

// Which module

it('answers 404 for a module with no taggable model', function (string $module): void {
    moduleTagsGet('list', $module)->assertNotFound();
    moduleTagsGet('detail', $module, ['id' => $this->used->id])->assertNotFound();
})->with(['a module that is not there' => 'nowhere', 'a name that means every module elsewhere' => '0']);

it('answers 404 for a module whose models carry no tags', function (): void {
    HelpersCache::setModels('active', array_values(array_diff(models(), [TaggedNote::class])));

    moduleTagsGet('list', 'app')->assertNotFound();
});

it('names the taggable models of a module, whatever the case of its name', function (): void {
    expect(Tag::taggableClassesOf('App'))->toBe([TaggedNote::class])
        ->and(Tag::taggableClassesOf('app'))->toBe([TaggedNote::class])
        ->and(Tag::taggableClassesOf('Core'))->toBe([])
        ->and(Tag::taggableClassesOf('0'))->toBe([])
        ->and(Tag::taggableClassesOf(''))->toBe([]);
});

it('never answers for one address with the tags of another in one process', function (): void {
    moduleTagsAddBlog($this->unused);
    $service = DynamicEntityService::getInstance();
    $ids = static fn (string $module): array => $service->resolve('tags', module: $module)->newQuery()->orderBy('id')->pluck('id')->all();

    foreach ([1, 2] as $round) {
        expect($ids('app'))->toBe([$this->used->id])
            ->and($ids('core'))->toBe([$this->used->id, $this->unused->id])
            ->and($ids('blog'))->toBe([$this->unused->id]);
    }

    expect(moduleTagsIds('blog'))->toBe([$this->unused->id])
        ->and(moduleTagsIds('app'))->toBe([$this->used->id])
        ->and(moduleTagsIds('core'))->toBe([$this->used->id, $this->unused->id]);
});

it('limits a copy and leaves the tag it is asked on as it was', function (): void {
    $full = new Tag();
    $limited = $full->limitedToModule('app');

    expect($limited->newQuery()->count())->toBe(1)
        ->and($full->newQuery()->count())->toBe(2)
        ->and($full->limitedToModule('nowhere')->newQuery()->count())->toBe(0);
});

it('keeps the limit without the global scopes and through serialization', function (): void {
    $limited = new Tag()->limitedToModule('app');

    expect($limited->newQuery()->withoutGlobalScopes()->pluck('id')->all())->toBe([$this->used->id])
        ->and($limited->newQueryWithoutScopes()->pluck('id')->all())->toBe([$this->used->id])
        ->and(unserialize(serialize($limited))->newQuery()->pluck('id')->all())->toBe([$this->used->id]);
});

it('does not limit the tags it reads', function (): void {
    $tag = new Tag()->limitedToModule('app')->newQuery()->sole();

    expect($tag->newQuery()->count())->toBe(2)
        ->and($tag->deniedCrudWrites())->toBe([])
        ->and($tag->fresh()?->is($this->used))->toBeTrue();
});

// Writes

dataset('generic writes', [
    'insert' => ['insert', 'POST', 'insert', ['type' => 'new', 'translations' => [['locale' => 'en', 'name' => 'Brand new']]]],
    'update' => ['update', 'PATCH', 'replace', ['translations' => [['locale' => 'en', 'name' => 'Renamed tag']]]],
    'delete' => ['delete', 'DELETE', 'delete', []],
    'inactivate' => ['delete', 'PATCH', 'inactivate', []],
    'activate (restore)' => ['restore', 'PATCH', 'activate', []],
    'revert' => ['update', 'POST', 'revert', ['revision' => 1, 'expected_revision' => 1]],
    'approve' => ['approve', 'PATCH', 'approve', []],
    'disapprove' => ['disapprove', 'PATCH', 'disapprove', []],
    'withdraw' => ['withdraw', 'PATCH', 'withdraw', ['modification' => 1]],
    'lock' => ['lock', 'PATCH', 'lock', []],
    'unlock' => ['unlock', 'PATCH', 'unlock', []],
]);

it('refuses every generic write on the tags of a module', function (string $operation, string $method, string $route, array $body): void {
    $before = $this->used->fresh()->toArray();
    $refusal = CrudWriteNotAllowedException::for(new Tag(), $operation)->getMessage();

    moduleTagsWrite($method, $route, 'app', $operation === 'insert' ? $body : ['id' => $this->used->id, ...$body])
        ->assertForbidden()
        ->assertJsonPath('error', $refusal);

    expect($this->used->fresh()->toArray())->toBe($before)
        ->and(Tag::withTrashed()->count())->toBe(2);
})->with('generic writes');

it('refuses every generic write that names many tags of a module', function (string $operation, string $method, string $route, array $body): void {
    $this->note->tags()->attach($this->unused->id);
    $before = Tag::withTrashed()->orderBy('id')->get()->toArray();
    $records = $operation === 'insert' ? [$body, $body] : [['id' => $this->used->id, ...$body], ['id' => $this->unused->id, ...$body]];

    moduleTagsWrite($method, $route, 'app', $records)
        ->assertForbidden()
        ->assertJsonPath('error', CrudWriteNotAllowedException::for(new Tag(), $operation)->getMessage());

    expect(Tag::withTrashed()->orderBy('id')->get()->toArray())->toBe($before);
})->with([
    'insert' => ['insert', 'POST', 'insert', ['type' => 'new']],
    'update' => ['update', 'PATCH', 'replace', ['translations' => [['locale' => 'en', 'name' => 'Renamed tag']]]],
    'delete' => ['delete', 'DELETE', 'delete', []],
    'inactivate' => ['delete', 'PATCH', 'inactivate', []],
    'activate' => ['restore', 'PATCH', 'activate', []],
    'lock' => ['lock', 'PATCH', 'lock', []],
    'unlock' => ['unlock', 'PATCH', 'unlock', []],
]);

it('leaves out of these tests no write route of the generic CRUD', function (): void {
    $not_generic_writes = ['core.crud.list', 'core.crud.facets', 'core.crud.aggregate', 'core.crud.search', 'core.crud.cache-clear', 'core.crud.domain-action'];
    $writes = collect(Routes::getRoutes()->getRoutes())
        ->filter(static fn (Route $route): bool => str_starts_with((string) $route->getName(), 'core.crud.')
            && $route->getControllerClass() === CrudController::class
            && array_diff($route->methods(), ['GET', 'HEAD']) !== []
            && ! in_array($route->getName(), $not_generic_writes, true))
        ->map(static fn (Route $route): string => str_replace('core.crud.', '', (string) $route->getName()))
        ->sort()
        ->values()
        ->all();

    expect($writes)->toBe(['activate', 'approve', 'delete', 'disapprove', 'inactivate', 'insert', 'lock', 'replace', 'revert', 'unlock', 'withdraw']);
});

it('refuses insert, update, delete, restore and revert on the tags of a module and accepts them on the full list', function (): void {
    moduleTagsKeepVersions();
    $tag = Tag::factory()->create(['type' => 'first']);
    $this->note->tags()->attach($tag->id);
    $created = (int) $tag->currentRevision();
    $write = static fn (string $module, string $method, string $route, array $body): TestResponse => moduleTagsWrite($method, $route, $module, $body);

    $insert = ['type' => 'new', 'translations' => [['locale' => LocaleContext::getDefault(), 'name' => 'Brand new']]];
    $write('app', 'POST', 'insert', $insert)->assertForbidden();
    $write('core', 'POST', 'insert', $insert)->assertCreated();
    expect(Tag::query()->get()->pluck('name')->filter(static fn (?string $name): bool => $name === 'Brand new'))->toHaveCount(1);

    $name = $tag->fresh()->name;
    $update = ['id' => $tag->id, 'translations' => [['locale' => LocaleContext::getDefault(), 'name' => 'Renamed tag']]];
    $write('app', 'PATCH', 'replace', $update)->assertForbidden();
    expect($tag->fresh()->name)->toBe($name);
    $write('core', 'PATCH', 'replace', $update)->assertOk();
    expect($tag->fresh()->name)->toBe('Renamed tag');

    $tag->fresh()->update(['type' => 'second']);
    $revert = ['id' => $tag->id, 'revision' => $created, 'expected_revision' => (int) $tag->fresh()->currentRevision()];
    $write('app', 'POST', 'revert', $revert)->assertForbidden();
    expect($tag->fresh()->type)->toBe('second');
    $write('core', 'POST', 'revert', $revert)->assertOk();
    expect($tag->fresh()->type)->toBe('first');

    $key = ['id' => $tag->id];
    $write('core', 'PATCH', 'inactivate', $key)->assertOk();
    $write('app', 'PATCH', 'activate', $key)->assertForbidden();
    expect(Tag::withTrashed()->find($tag->id)->trashed())->toBeTrue();
    $write('core', 'PATCH', 'activate', $key)->assertOk();
    expect($tag->fresh()->trashed())->toBeFalse();

    $write('app', 'DELETE', 'delete', $key)->assertForbidden();
    expect($tag->fresh())->not->toBeNull();
    $write('core', 'DELETE', 'delete', $key)->assertOk();
    expect(Tag::withTrashed()->find($tag->id))->toBeNull();
});

it('denies the generic writes on the limited form only', function (): void {
    expect(new Tag())->toBeInstanceOf(RestrictsCrudWrites::class)
        ->and(new Tag()->deniedCrudWrites())->toBe([])
        ->and(new Tag()->limitedToModule('app')->deniedCrudWrites())->toContain('insert', 'update', 'delete', 'forceDelete', 'restore', 'approve', 'disapprove', 'withdraw', 'lock', 'unlock');
});

it('flags the tags of a module as not writable to a caller who may write tags', function (): void {
    moduleTagsCaller(['select', 'update', 'delete']);
    $abilities = fn (string $module): array => collect(moduleTagsGet('list', $module, ['abilities' => ['update', 'delete']])->assertOk()->json('data'))->firstWhere('id', $this->used->id)['_abilities'];

    expect($abilities('app'))->toBe(['update' => false, 'delete' => false])
        ->and($abilities('core'))->toBe(['update' => true, 'delete' => true]);
});

// Permissions: the limit is not one

it('applies the ACL of the caller on both addresses', function (): void {
    $hidden = Tag::factory()->create(['type' => 'secret']);
    $this->note->tags()->attach($hidden->id);

    expect(moduleTagsIds('app'))->toBe([$this->used->id, $hidden->id]);

    moduleTagsCaller(['select'], hidden_type: 'secret');

    expect(moduleTagsIds('app'))->toBe([$this->used->id])
        ->and(moduleTagsIds('core'))->toBe([$this->used->id, $this->unused->id]);
    moduleTagsGet('detail', 'app', ['id' => $hidden->id])->assertNotFound();
    moduleTagsGet('detail', 'core', ['id' => $hidden->id])->assertNotFound();
});

it('refuses a caller without the select permission on both addresses', function (string $module): void {
    Permission::findOrCreate(PermissionName::forClass(Tag::class, 'select'), 'web');
    moduleTagsCaller([]);

    moduleTagsGet('list', $module)->assertForbidden();
    moduleTagsGet('detail', $module, ['id' => $this->used->id])->assertForbidden();
    moduleTagsGet('facets', $module, ['columns' => ['type']])->assertForbidden();
    moduleTagsGet('aggregate', $module, ['measures' => [['fn' => 'count']]])->assertForbidden();
})->with(['app', 'core']);

// Cache

it('refreshes the cached list of the module when a tag is attached or detached', function (): void {
    app()->instance(ICacheLabelIndex::class, new ArrayLabelIndex());

    expect(moduleTagsIds('app'))->toBe([$this->used->id]);
    $this->note->tags()->attach($this->unused->id);
    expect(moduleTagsIds('app'))->toBe([$this->used->id, $this->unused->id]);
    $this->note->tags()->detach($this->used->id);
    expect(moduleTagsIds('app'))->toBe([$this->unused->id]);
});

it('makes the reads of the limited form depend on the links, and those of the full list not', function (): void {
    $labels = static function (string $module): array {
        $data = new ListRequestData(new ListRequest(), 'tags', ['sort' => []], 'id', $module);

        return app(CrudCacheDependencyResolver::class)->forRequest($data->model, $data, null, false)->labels;
    };

    expect($labels('app'))->toContain(CacheLabel::table(CoreTables::Taggables->value))
        ->and($labels('core'))->not->toContain(CacheLabel::table(CoreTables::Taggables->value));
});
