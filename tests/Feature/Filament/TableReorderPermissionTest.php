<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Stubs\Filament\OrderedListing;
use Laraplate\Core\Tests\Stubs\Filament\OrderedListingsPage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;

/**
 * Reordering writes `order_column` through the query builder: no policy and no model event stands behind it, so the
 * table is the only place that can ask for the permission.
 *
 * The users sign in on the guard of the panel, `admin`, while the permissions exist for `web` and `api` only, as
 * `permission:refresh` creates them.
 */
beforeEach(function (): void {
    Schema::create(OrderedListing::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->integer('order_column')->nullable();
        $table->timestamps();
        $table->softDeletes();
        $table->boolean('is_deleted')->storedAs('deleted_at IS NOT NULL');
    });

    Filament::setCurrentPanel('admin');

    foreach (['select', 'insert', 'update', 'delete', 'restore'] as $operation) {
        Permission::findOrCreate(orderedListingPermission($operation), 'web');
        Permission::findOrCreate(orderedListingPermission($operation), 'api');
    }

    $this->first = OrderedListing::query()->create(['code' => 'first']);
    $this->second = OrderedListing::query()->create(['code' => 'second']);
    $this->third = OrderedListing::query()->create(['code' => 'third']);
    $this->keys = [$this->third->getKey(), $this->second->getKey(), $this->first->getKey()];
});

afterEach(fn () => Schema::dropIfExists(OrderedListing::TABLE));

dataset('users without the update permission', [
    'select only' => ['select'],
    'every permission but update' => ['select', 'insert', 'delete', 'restore'],
    'no permission' => [],
]);

function orderedListingPermission(string $operation): string
{
    return 'default.' . OrderedListing::TABLE . '.' . $operation;
}

/**
 * Signs in a user whose one role holds these permissions of the table.
 */
function orderedListingUser(string ...$operations): Role
{
    $role = Role::findOrCreate('ordered_listings_' . uniqid(), 'web');

    foreach ($operations as $operation) {
        $role->givePermissionTo(orderedListingPermission($operation));
    }

    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->assignRole($role);
    test()->actingAs($user, 'admin');

    return $role;
}

/**
 * @return array<string, int>
 */
function orderedListingPositions(): array
{
    return OrderedListing::query()->withTrashed()->orderBy('id')->pluck('order_column', 'code')->all();
}

function orderedListings(): Testable
{
    return Livewire::test(OrderedListingsPage::class)->loadTable();
}

/**
 * Gives the signed-in user the entry to the panel.
 */
function admitToThePanel(): void
{
    // Written as a row: the rules of the model do not take the name.
    DB::table((new Permission)->getTable())->insert(['name' => '*', 'guard_name' => 'admin', 'created_at' => now(), 'updated_at' => now()]);
    Auth::guard('admin')->user()->permissions()->attach(Permission::query()->where('name', '*')->sole()->getKey());
    app(PermissionRegistrar::class)->forgetCachedPermissions();
}

/**
 * Starts a request of the browser: on the default guard of the application, with the user read again.
 */
function startNextPanelRequest(): void
{
    Auth::shouldUse('web');
    Auth::guard('admin')->setUser(User::query()->findOrFail(Auth::guard('admin')->id()));
    Once::flush();
}

/**
 * Opens the page at its address, through the middleware of the panel.
 */
function openOrderedListingsInThePanel(): TestResponse
{
    $panel = Filament::getPanel('admin');
    Route::middleware([...$panel->getMiddleware(), ...$panel->getAuthMiddleware()])
        ->name('filament.' . $panel->getId() . '.')
        ->prefix($panel->getPath())
        ->group(static fn () => OrderedListingsPage::registerRoutes($panel));

    startNextPanelRequest();

    return test()->get('/' . $panel->getPath() . '/' . OrderedListingsPage::getSlug($panel));
}

/**
 * Sends the reorder to the endpoint of Livewire, as the opened page does.
 *
 * @param  list<int>  $keys
 */
function reorderInThePanel(TestResponse $page, array $keys): TestResponse
{
    preg_match_all('/wire:snapshot="([^"]+)"/', (string) $page->getContent(), $matches);
    $snapshot = collect($matches[1])
        ->map(static fn (string $encoded): string => html_entity_decode($encoded, ENT_QUOTES))
        ->sole(static fn (string $decoded): bool => str_contains($decoded, 'isTableReordering'));

    startNextPanelRequest();

    return test()->withHeaders(['X-Livewire' => '1'])->postJson(app('livewire')->getUpdateUri(), [
        '_token' => csrf_token(),
        'components' => [[
            'snapshot' => $snapshot,
            'updates' => (object) [],
            'calls' => [
                ['path' => '', 'method' => 'loadTable', 'params' => [], 'metadata' => (object) []],
                ['path' => '', 'method' => 'reorderTable', 'params' => [$keys], 'metadata' => (object) []],
            ],
        ]],
    ]);
}

it('reorders for who holds the update permission', function (): void {
    orderedListingUser('select', 'update');

    $page = orderedListings();

    expect($page->instance()->getTable()->isReorderable())->toBeTrue();
    $page->assertSeeHtml('wire:click="toggleTableReordering"')
        ->call('toggleTableReordering')
        ->call('reorderTable', $this->keys)
        ->assertSuccessful();

    expect(orderedListingPositions())->toBe(['first' => 3, 'second' => 2, 'third' => 1]);
});

it('does not offer the reorder without the update permission', function (string ...$operations): void {
    orderedListingUser(...$operations);

    $page = orderedListings();

    expect($page->instance()->getTable()->isReorderable())->toBeFalse();
    $page->assertDontSeeHtml('wire:click="toggleTableReordering"');
})->with('users without the update permission');

it('does not accept a reorder called directly without the update permission', function (string ...$operations): void {
    orderedListingUser(...$operations);

    orderedListings()
        ->call('toggleTableReordering')
        ->call('reorderTable', $this->keys)
        ->call('moveTableRecord', (string) $this->first->getKey(), 'down');

    expect(orderedListingPositions())->toBe(['first' => 1, 'second' => 2, 'third' => 3]);
})->with('users without the update permission');

it('moves a record with the buttons of the row', function (): void {
    orderedListingUser('select', 'update');

    orderedListings()
        ->call('toggleTableReordering')
        ->call('moveTableRecord', (string) $this->first->getKey(), 'down');

    expect(orderedListingPositions())->toBe(['first' => 2, 'second' => 1, 'third' => 3]);
});

it('leaves alone the rows in the bin and the keys of no row', function (): void {
    orderedListingUser('select', 'update');
    OrderedListing::query()->whereKey($this->third->getKey())->toBase()->update(['deleted_at' => now()]);

    orderedListings()->call('reorderTable', [...$this->keys, 987654]);

    expect(orderedListingPositions())->toBe(['first' => 3, 'second' => 2, 'third' => 3]);
});

it('refuses who loses the permission while the page is open', function (): void {
    $role = orderedListingUser('select', 'update');
    $page = orderedListings()->call('toggleTableReordering');

    $role->revokePermissionTo(orderedListingPermission('update'));
    // The next request: the user is read again and nothing is remembered of the previous one.
    $this->actingAs(User::query()->findOrFail(auth()->id()), 'admin');
    Once::flush();
    $page->call('reorderTable', $this->keys);

    expect(orderedListingPositions())->toBe(['first' => 1, 'second' => 2, 'third' => 3]);
});

it('reorders through the panel for who may enter it and holds the update permission', function (): void {
    orderedListingUser('select', 'update');
    admitToThePanel();

    $page = openOrderedListingsInThePanel()->assertOk();
    reorderInThePanel($page, $this->keys)->assertOk()->assertSee('wire:click=\\"toggleTableReordering\\"', false);

    expect(orderedListingPositions())->toBe(['first' => 3, 'second' => 2, 'third' => 1]);
});

it('does not reorder through the panel for who may enter it without the update permission', function (string ...$operations): void {
    orderedListingUser(...$operations);
    admitToThePanel();

    $page = openOrderedListingsInThePanel()->assertOk();
    reorderInThePanel($page, $this->keys)->assertOk()->assertDontSee('wire:click=\\"toggleTableReordering\\"', false);

    expect(orderedListingPositions())->toBe(['first' => 1, 'second' => 2, 'third' => 3]);
})->with([
    'select only' => ['select'],
    'panel entry only' => [],
]);

it('does not open the page to who may not enter the panel', function (): void {
    orderedListingUser('select', 'update');

    openOrderedListingsInThePanel()->assertForbidden();
});

it('reorders through the panel for the super admin', function (): void {
    orderedListingUser();
    Auth::guard('admin')->user()->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));

    $page = openOrderedListingsInThePanel()->assertOk();
    reorderInThePanel($page, $this->keys)->assertOk();

    expect(orderedListingPositions())->toBe(['first' => 3, 'second' => 2, 'third' => 1]);
});
