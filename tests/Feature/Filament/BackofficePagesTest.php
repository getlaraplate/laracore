<?php

declare(strict_types=1);

use function Filament\get_authorization_response;

use Filament\Actions\AttachAction;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Resources\Resource as FilamentResource;
use Filament\Widgets\Widget;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Laraplate\Core\Filament\LaraplatePanel;
use Laraplate\Core\Filament\LaraplatePanelProvider;
use Laraplate\Core\Filament\Pages\CacheHealth;
use Laraplate\Core\Filament\Pages\HorizonHealth;
use Laraplate\Core\Filament\Pages\PhpInfo;
use Laraplate\Core\Filament\Pages\Swagger;
use Laraplate\Core\Filament\Pages\Welcome;
use Laraplate\Core\Filament\Resources\Roles\RoleResource;
use Laraplate\Core\Filament\Support\UndeclaredComponents;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Stubs\Filament\ApplicationRoleResource;
use Laraplate\Core\Tests\Stubs\Filament\DeclaredPage;
use Laraplate\Core\Tests\Stubs\Filament\ManageRolesOfAUser;
use Laraplate\Core\Tests\Stubs\Filament\OrderedListing;
use Laraplate\Core\Tests\Stubs\Filament\ResourceWithTheModuleAnswer;
use Laraplate\Core\Tests\Stubs\Filament\UndeclaredPage;
use Laraplate\Core\Tests\Stubs\Filament\UndeclaredRoleResource;
use Laraplate\Core\Tests\Stubs\Filament\UndeclaredWidget;
use Laraplate\Core\Tests\Support\BackofficeBrowser;
use Laraplate\Core\Tests\Support\Unattended;
use Livewire\Livewire;

// Every page and every widget of the backoffice says who may open it; one that does not is the superadmin's.

function asSuperadmin(User $user): void
{
    Unattended::run(static fn () => $user->syncRoles(Role::findOrCreate((string) config('permission.roles.superadmin'), 'web')));
}

/**
 * Registers components in the panel, with the routes of their pages.
 *
 * @param  list<class-string<Page>>  $pages
 * @param  list<class-string<FilamentResource>>  $resources
 * @param  list<class-string<Widget>>  $widgets
 */
function addToThePanel(array $pages = [], array $resources = [], array $widgets = []): Panel
{
    $panel = Filament::getPanel('admin')->pages($pages)->resources($resources)->widgets($widgets);
    Route::middleware([...$panel->getMiddleware(), ...$panel->getAuthMiddleware()])
        ->name('filament.' . $panel->getId() . '.')
        ->prefix($panel->getPath())
        ->group(static function () use ($panel, $pages, $resources): void {
            array_map(static fn (string $page) => $page::registerRoutes($panel), $pages);
            array_map(static fn (string $resource) => $resource::registerRoutes($panel), $resources);
        });
    // The names of routes added to cached ones are found in a new collection.
    $routes = new RouteCollection;
    array_map($routes->add(...), Route::getRoutes()->getRoutes());
    Route::setRoutes($routes);

    return $panel;
}

it('opens the pages about the installation to the superadmin alone', function (string $page): void {
    $user = BackofficeBrowser::signIn(new Role(), 'select', 'insert', 'update', 'delete');

    BackofficeBrowser::open($page::getUrl())->assertForbidden();
    expect($page::canAccess())->toBeFalse();

    asSuperadmin($user);

    BackofficeBrowser::open($page::getUrl())->assertOk();
})->with([PhpInfo::class, CacheHealth::class, HorizonHealth::class]);

it('opens to who enters the pages that greet them', function (string $page): void {
    BackofficeBrowser::signIn(new Role());

    BackofficeBrowser::open($page::getUrl())->assertOk();
})->with([Welcome::class, Swagger::class]);

it('shows of PHP neither the environment, nor the variables, nor the headers of the request', function (): void {
    putenv('BACKOFFICE_PROBE=probe-of-the-environment');
    $_ENV['BACKOFFICE_PROBE'] = $_SERVER['BACKOFFICE_PROBE'] = 'probe-of-the-variables';
    asSuperadmin(BackofficeBrowser::signIn(new Role()));

    try {
        $page = BackofficeBrowser::open(PhpInfo::getUrl())->assertOk()->assertSee(PHP_VERSION);
        $report = PhpInfo::report();
    } finally {
        putenv('BACKOFFICE_PROBE');
        unset($_ENV['BACKOFFICE_PROBE'], $_SERVER['BACKOFFICE_PROBE']);
    }

    $page->assertDontSee('BACKOFFICE_PROBE')->assertDontSee('probe-of-the');
    expect($report)->not->toContain('BACKOFFICE_PROBE')
        ->and($report)->not->toContain('PHP Variables')
        ->and($report)->toContain('memory_limit');
});

it('closes a page, a resource and a widget that do not say who may open them', function (): void {
    $panel = addToThePanel([UndeclaredPage::class, DeclaredPage::class], [UndeclaredRoleResource::class], [UndeclaredWidget::class]);
    $user = BackofficeBrowser::signIn(new Role(), 'select', 'insert', 'update');

    BackofficeBrowser::open(UndeclaredPage::getUrl())->assertForbidden();
    BackofficeBrowser::open(UndeclaredRoleResource::getUrl())->assertForbidden();
    BackofficeBrowser::open(DeclaredPage::getUrl())->assertOk()
        ->assertSee(DeclaredPage::getUrl(), false)
        ->assertDontSee(UndeclaredPage::getUrl(), false)
        ->assertDontSee(UndeclaredRoleResource::getUrl(), false);
    expect($panel->getPages())->toContain(DeclaredPage::class)->not->toContain(UndeclaredPage::class)
        ->and($panel->getResources())->toContain(RoleResource::class)->not->toContain(UndeclaredRoleResource::class)
        ->and($panel->getWidgets())->not->toContain(UndeclaredWidget::class);

    asSuperadmin($user);

    BackofficeBrowser::open(UndeclaredPage::getUrl())->assertOk();
    BackofficeBrowser::open(UndeclaredRoleResource::getUrl())->assertOk();
    expect($panel->getWidgets())->toContain(UndeclaredWidget::class);
});

it('refuses a call of a page that does not say who may open it, once who opened it is no longer the superadmin', function (): void {
    addToThePanel([UndeclaredPage::class]);
    $user = BackofficeBrowser::signIn(new Role());
    asSuperadmin($user);
    $page = BackofficeBrowser::open(UndeclaredPage::getUrl())->assertOk();

    Unattended::run(static fn () => $user->syncRoles(Role::findByName('backoffice', 'web')));

    BackofficeBrowser::call(BackofficeBrowser::snapshot($page, '.undeclared-page"'), '$refresh')->assertForbidden();
});

it('names in the log, once a day, what does not say who may open it', function (): void {
    $panel = addToThePanel([UndeclaredPage::class, DeclaredPage::class], [UndeclaredRoleResource::class], [UndeclaredWidget::class]);
    $log = Log::spy();

    $panel->warnAboutUndeclaredComponents();
    $panel->warnAboutUndeclaredComponents();

    $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => array_intersect([UndeclaredPage::class, UndeclaredRoleResource::class, UndeclaredWidget::class], $context['components']) !== []
        && ! in_array(DeclaredPage::class, $context['components'], true));
});

it('has every page, resource and widget of Core say who may open it', function (): void {
    $panel = Filament::getPanel('admin');
    $components = array_filter(
        [...$panel->getPages(), ...$panel->getResources(), ...$panel->getWidgets()],
        static fn (mixed $component): bool => is_string($component) && str_starts_with($component, 'Laraplate\\Core\\'),
    );

    expect($components)->not->toBeEmpty()
        ->and(array_values(array_filter($components, UndeclaredComponents::contains(...))))->toBe([]);
});

it('holds the rules in the panel it builds whatever its id, and in no other', function (): void {
    BackofficeBrowser::signIn(new Role());
    $update = static fn (): bool => get_authorization_response('update', OrderedListing::class)->allowed();

    config(['laraplate.panel.id' => 'office']);
    $built = new LaraplatePanelProvider(app())->panel(LaraplatePanel::make());
    config(['laraplate.panel.id' => 'admin']);
    Filament::setCurrentPanel($built);
    expect($built->getId())->toBe('office')->and($update())->toBeFalse();

    Filament::setCurrentPanel(Panel::make()->id('admin'));
    expect($update())->toBeTrue();
});

it('ties a record from a page of related records for who may update the owner', function (array $operations, bool $tied): void {
    $owner = Unattended::run(static fn (): App\Models\User => App\Models\User::query()->create(User::factory()->raw()));
    $role = Unattended::run(static fn (): Role => Role::findOrCreate('tied', 'web'));
    BackofficeBrowser::grant(BackofficeBrowser::signIn($owner, 'select', ...$operations), 'default.vend_roles.select');
    Filament::bootCurrentPanel();

    Livewire::test(ManageRolesOfAUser::class, ['record' => $owner->getKey()])
        ->call('mountAction', AttachAction::getDefaultName(), [], ['table' => true])
        ->set('mountedActions.0.data.recordId', $role->getKey())
        ->call('callMountedAction');

    expect(DB::table('vend_model_has_roles')->where('model_id', $owner->getKey())->exists())->toBe($tied);
})->with([
    'without update' => [['insert', 'delete'], false],
    'with update' => [['update'], true],
]);

it('opens a resource of the application, which is in no module, to who may read its list', function (): void {
    BackofficeBrowser::signIn(new Role());
    expect(ApplicationRoleResource::canAccess())->toBeFalse();

    BackofficeBrowser::signIn(new Role(), 'select');
    expect(ApplicationRoleResource::canAccess())->toBeTrue();
});

it('takes the answer of the package for the modules as no answer, also where it comes from its trait', function (): void {
    expect(UndeclaredComponents::contains(ResourceWithTheModuleAnswer::class))->toBeTrue()
        ->and(UndeclaredComponents::contains(ApplicationRoleResource::class))->toBeFalse();
});
