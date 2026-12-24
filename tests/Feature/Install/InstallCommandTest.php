<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\ProcessResult;
use Laraplate\Core\Install\Steps\ApplicationRoutesStep;
use Laraplate\Core\Install\UserModelPatcher;
use Laraplate\Core\Tests\Stubs\Install\FakeModuleDependencies;
use Laraplate\Core\Tests\Stubs\Install\FakePlatformFacts;
use Laraplate\Core\Tests\Stubs\Install\FakeProcessRunner;
use Laraplate\Core\Tests\Support\InstallSandbox;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * laraplate:install end to end on a temporary application, with a fake runner in place of composer and of the
 * artisan child processes. The sandbox holds the stock Laravel 13 app/Models/User.php.
 */

beforeEach(function (): void {
    $this->sandbox = InstallSandbox::create();
    $this->core = dirname(__DIR__, 3);
    $this->facts = new FakePlatformFacts(installedPackages: ['getlaraplate/laracore', 'getlaraplate/laracms']);
    // An application without routes, before and after Laraplate is enabled, whose migrations are pending.
    $this->runner = new FakeProcessRunner(answers: [
        'route:list' => new ProcessResult(0, '[]'),
        'migrate:status' => new ProcessResult(1, "\n  Migration name .... Batch / Status\n  2024_03_30_150000_integrate_users_table .... Pending\n"),
    ]);
    $this->app->instance(PlatformFacts::class, $this->facts);
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new FakeModuleDependencies());

    // A module checkout whose directory name differs from its module name.
    $this->sandbox->write('Modules/Cms/composer.json', '{"name":"getlaraplate/laracms"}');
    $this->sandbox->write('Modules/Cms/module.json', '{"name":"CMS"}');
    $this->sandbox->write('bootstrap/app.php', "<?php\n\n\$middleware->throttleWithRedis();\n\$middleware->web(append: ['auth.session']);\n");

    $this->continue = ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/laracms'];
    $this->artisanCommand = fn (string ...$arguments): array => [PHP_BINARY, $this->sandbox->path('artisan'), ...$arguments];
    $this->noPendingMigrations = new ProcessResult(0, "\n   INFO  No pending migrations.\n\n");

    // Everything but the user model and the migrations already done, so that a test asks only about those.
    $this->configured = function (): void {
        $this->sandbox->write('config/laraplate.php', (string) file_get_contents($this->core . '/config/laraplate.php'));
        $this->sandbox->write('composer.json', json_encode(['name' => 'acme/shop', 'scripts' => [
            'post-autoload-dump' => ['@php artisan filament:upgrade'],
            'post-update-cmd' => ['@php artisan vendor:publish --tag=laravel-assets --ansi --force'],
        ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    };

    // Core's users migration reverted: the users table of a stock Laravel 13 application, with rows.
    $this->stockUsersTable = function (array $names): void {
        /** @var Migration $migration */
        $migration = require $this->core . '/database/migrations/2024_03_30_150000_integrate_users_table.php';
        $migration->down();

        foreach ($names as $index => $name) {
            DB::table('users')->insert(['name' => $name, 'email' => "user-{$index}@example.test", 'password' => 'secret']);
        }
    };
});

afterEach(function (): void {
    $this->sandbox->destroy();
});

it('installs into a clean application', function (): void {
    $this->facts->installedPackages = [];

    $this->artisan('laraplate:install', ['--modules' => 'cms'])
        ->expectsOutputToContain('composer require getlaraplate/laracore getlaraplate/laracms')
        ->expectsConfirmation('Run this command now?', 'yes')
        ->assertSuccessful();

    expect(array_column($this->runner->calls, 'command'))->toBe([
        ['composer', 'require', 'getlaraplate/laracore', 'getlaraplate/laracms'],
        ($this->artisanCommand)('laraplate:install', '--continue', '--modules=getlaraplate/laracore,getlaraplate/laracms'),
    ]);

    // What the fresh process does once composer has installed the packages.
    $this->facts->installedPackages = ['getlaraplate/laracore', 'getlaraplate/laracms'];
    $this->runner->calls = [];

    $this->artisan('laraplate:install', $this->continue)
        ->expectsOutputToContain('-class User extends Authenticatable')
        ->expectsOutputToContain('+class User extends CoreUser')
        ->expectsOutputToContain('+            ...parent::casts(),')
        ->expectsConfirmation('Apply this change to app/Models/User.php?', 'yes')
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'yes')
        ->expectsConfirmation('Apply this change to composer.json?', 'yes')
        ->expectsConfirmation('Run php artisan migrate --force now?', 'yes')
        ->expectsOutputToContain('Ran the migrations')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('app/Models/User.php')))->toBe(new UserModelPatcher()->patch(InstallSandbox::userModel('Plain'))->patched)
        ->and(file_get_contents($this->sandbox->path('config/horizon.php')))->toBe(file_get_contents($this->core . '/resources/install/config/horizon.php'))
        ->and(file_get_contents($this->sandbox->path('config/modules.php')))->toBe(file_get_contents($this->core . '/resources/install/config/modules.php'))
        ->and(json_decode((string) file_get_contents($this->sandbox->path('modules_statuses.json')), true))->toBe(['Core' => true, 'CMS' => true])
        ->and(file_exists($this->sandbox->path('config/auth.php')))->toBeFalse()
        ->and(array_column($this->runner->calls, 'command'))->toBe([
            ($this->artisanCommand)('route:list', '--json'),
            ($this->artisanCommand)('config:clear'),
            ($this->artisanCommand)('route:clear'),
            ($this->artisanCommand)('filament:assets'),
            ($this->artisanCommand)('route:list', '--json'),
            ($this->artisanCommand)('migrate:status', '--pending=1', '--no-ansi'),
            ($this->artisanCommand)('migrate', '--force'),
        ])
        ->and($this->runner->commandsWith('vendor:publish'))->toBe([]);
});

it('installs into an application with its own user and published auth config', function (string $auth, string $expected): void {
    ($this->configured)();
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('OwnCasts'));
    $this->sandbox->write('config/auth.php', $auth);

    $command = $this->artisan('laraplate:install', $this->continue)
        ->expectsOutputToContain("+#[Fillable(['name', 'email', 'password', 'nickname'])]")
        ->expectsOutputToContain('+            ...parent::casts(),')
        ->doesntExpectOutputToContain('which the change cannot merge')
        ->expectsConfirmation('Apply this change to app/Models/User.php?', 'yes');

    if ($auth !== $expected) {
        $command->expectsOutputToContain("+            'model' => env('AUTH_MODEL', \\App\\Models\\User::class),")
            ->expectsConfirmation('Apply this change to config/auth.php?', 'yes');
    }

    $command->assertSuccessful()->run();

    expect(file_get_contents($this->sandbox->path('config/auth.php')))->toBe($expected)
        ->and(file_get_contents($this->sandbox->path('app/Models/User.php')))->toContain('class User extends CoreUser')
        ->and((require $this->sandbox->path('config/auth.php'))['providers']['users']['model'])->toBe('App\Models\User');
})->with([
    'keeps the stock model' => [
        $stockAuth = <<<'PHP'
            <?php

            use App\Models\User;

            return [
                'defaults' => [
                    'guard' => env('AUTH_GUARD', 'web'),
                    'passwords' => env('AUTH_PASSWORD_BROKER', 'users'),
                ],

                'guards' => [
                    'web' => [
                        'driver' => 'session',
                        'provider' => 'users',
                    ],
                ],

                'providers' => [
                    'users' => [
                        'driver' => 'eloquent',
                        'model' => env('AUTH_MODEL', User::class),
                    ],
                ],

                'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),
            ];

            PHP,
        $stockAuth,
    ],
    'points another model at the application user' => [
        str_replace("env('AUTH_MODEL', User::class)", 'App\Models\Account::class', $stockAuth),
        str_replace("env('AUTH_MODEL', User::class)", "env('AUTH_MODEL', \\App\\Models\\User::class)", $stockAuth),
    ],
]);

it('stops when the environment points the auth model at another class', function (): void {
    ($this->configured)();
    $this->sandbox->write('config/auth.php', "<?php\n\nreturn ['providers' => ['users' => ['driver' => 'eloquent', 'model' => env('AUTH_MODEL', App\\Models\\User::class)]]];\n");
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $before = $this->sandbox->hash();
    putenv('AUTH_MODEL=App\\Models\\Account');

    try {
        $this->artisan('laraplate:install', [...$this->continue, '--patch-user' => true, '--no-interaction' => true])
            ->expectsOutputToContain('The environment sets AUTH_MODEL to App\\Models\\Account, which config/auth.php reads for auth.providers.users.model. Set it to App\\Models\\User, or remove it')
            ->expectsOutputToContain('AUTH_MODEL=App\\Models\\User')
            ->assertExitCode(1);
    } finally {
        putenv('AUTH_MODEL');
    }

    expect($this->sandbox->hash())->toBe($before)
        ->and($this->runner->calls)->toBe([]);
});

it('stops when the environment points the auth model at another class and config/auth.php is not published', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $before = $this->sandbox->hash();
    putenv('AUTH_MODEL=App\\Models\\Account');

    try {
        $this->artisan('laraplate:install', [...$this->continue, '--patch-user' => true, '--no-interaction' => true])
            ->expectsOutputToContain('The environment sets AUTH_MODEL to App\\Models\\Account, which the config/auth.php of Laravel and Core, which the application has not published, reads for auth.providers.users.model.')
            ->expectsOutputToContain('AUTH_MODEL=App\\Models\\User')
            ->assertExitCode(1);
    } finally {
        putenv('AUTH_MODEL');
    }

    expect(is_file($this->sandbox->path('config/auth.php')))->toBeFalse()
        ->and($this->sandbox->hash())->toBe($before)
        ->and($this->runner->calls)->toBe([]);
});

it('reports the members a model already on core user replaces, and changes nothing', function (): void {
    ($this->configured)();
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->sandbox->write('app/Models/User.php', str_replace("    //\n", "    protected \$hidden = ['password'];\n", InstallSandbox::userModel('AlreadyCore')));
    $before = (string) file_get_contents($this->sandbox->path('app/Models/User.php'));

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('App\\Models\\User overrides hidden of Core\'s User: the model\'s own replaces Core\'s. Its hidden list replaces Core\'s: the two-factor secret and the social tokens are serialised unless it hides them too.')
        ->doesntExpectOutputToContain('which the change cannot merge')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('app/Models/User.php')))->toBe($before);

    $this->artisan('laraplate:install', [...$this->continue, '--pretend' => true])
        ->expectsOutputToContain('App\\Models\\User overrides hidden of Core\'s User: the model\'s own replaces Core\'s.')
        ->assertSuccessful();
});

it('shows backfill counts before migrating existing users', function (): void {
    ($this->configured)();
    ($this->stockUsersTable)(['Ada Lovelace', 'Ada Lovelace', 'Grace Hopper']);
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate'] = new ProcessResult(0, "MIGRATING the users table\n");
    $output = new BufferedOutput();

    $exitCode = Artisan::call('laraplate:install', [...$this->continue, '--migrate' => true, '--no-interaction' => true], $output);
    $printed = $output->fetch();
    $counts = mb_strpos($printed, 'The users table has 3 rows without a username');

    expect($exitCode)->toBe(0)
        ->and($counts)->not->toBeFalse()
        ->and($printed)->toContain('1 of them gets an id suffix')
        ->and($printed)->toContain('Back up the database')
        ->and($counts)->toBeLessThan(mb_strpos($printed, 'MIGRATING the users table'))
        ->and($this->runner->commandsWith('migrate'))->toBe([($this->artisanCommand)('migrate', '--force')])
        ->and(Schema::hasColumn('users', 'username'))->toBeFalse();
});

it('reports the application routes that laraplate routes replace or share a name with', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $route = static fn (string $method, string $uri, ?string $name, string $action, ?string $path = null): array => [
        'domain' => null, 'method' => $method, 'uri' => $uri, 'name' => $name, 'action' => $action, 'middleware' => ['web'], 'path' => $path,
    ];
    $application = [
        $route('GET|HEAD', '/', null, 'Closure', 'routes/web.php:7'),
        $route('GET|HEAD', 'dashboard', 'dashboard', 'Closure', 'routes/web.php:11'),
        $route('GET|HEAD', 'login', 'login', 'App\Http\Controllers\Auth\LoginController@show'),
        $route('POST', 'logout', 'logout', 'App\Http\Controllers\Auth\LoginController@logout'),
        $route('GET|HEAD', 'storage/{path}', 'storage.local', 'Closure', 'vendor/laravel/framework/src/Illuminate/Filesystem/FilesystemServiceProvider.php:98'),
        $route('GET|HEAD', 'up', null, 'Illuminate\Foundation\Http\HealthCheck'),
    ];
    // Once Laraplate is enabled: Fortify's login replaced the application's, which the list no longer shows, and
    // Fortify's logout carries the name of the application's.
    $enabled = [
        $route('GET|HEAD', '/', null, 'Closure', 'routes/web.php:7'),
        $route('GET|HEAD', 'admin', 'filament.admin.pages.dashboard', 'Filament\Pages\Dashboard'),
        $route('POST', 'app/auth/logout', 'logout', 'Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@destroy'),
        $route('GET|HEAD', 'app/crud/{entity}', 'core.crud.list', 'Laraplate\Core\Http\Controllers\CrudController@list'),
        $route('GET|HEAD', 'dashboard', 'dashboard', 'Closure', 'routes/web.php:11'),
        $route('GET|HEAD', 'login', 'login', 'Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@create'),
        $route('POST', 'logout', 'logout', 'App\Http\Controllers\Auth\LoginController@logout'),
        $route('GET|HEAD', 'storage/{path}', 'storage.local', 'Closure', 'vendor/laravel/framework/src/Illuminate/Filesystem/FilesystemServiceProvider.php:98'),
        $route('GET|HEAD', 'up', null, 'Illuminate\Foundation\Http\HealthCheck'),
    ];
    $this->runner->answers['route:list'] = [
        new ProcessResult(0, json_encode($application, JSON_THROW_ON_ERROR)),
        new ProcessResult(0, json_encode($enabled, JSON_THROW_ON_ERROR)),
    ];
    $output = new BufferedOutput();

    $exitCode = Artisan::call('laraplate:install', [...$this->continue, '--no-interaction' => true], $output);
    $printed = $output->fetch();

    expect($exitCode)->toBe(0)
        ->and($printed)->toContain('These application routes are replaced by a Laraplate route with the same method and URI, or share their name with one.')
        ->and($printed)->toContain('GET|HEAD login name login (App\Http\Controllers\Auth\LoginController@show)  clashes with  GET|HEAD login name login (Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@create)')
        ->and($printed)->toContain('POST logout name logout (App\Http\Controllers\Auth\LoginController@logout)  clashes with  POST app/auth/logout name logout (Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@destroy)')
        ->and(mb_substr_count($printed, 'clashes with'))->toBe(2)
        ->and(mb_strpos($printed, 'clashes with'))->toBeLessThan(mb_strpos($printed, 'Nothing to migrate'))
        ->and($this->runner->commandsWith('route:list'))->toBe([($this->artisanCommand)('route:list', '--json'), ($this->artisanCommand)('route:list', '--json')])
        ->and(array_search(($this->artisanCommand)('route:list', '--json'), array_column($this->runner->calls, 'command'), true))
        ->toBeLessThan(array_search(($this->artisanCommand)('config:clear'), array_column($this->runner->calls, 'command'), true));

    // Both listings read the route files, never a route cache, so every closure comes with the file that defines it.
    $listings = array_keys(array_filter(array_column($this->runner->calls, 'command'), static fn (array $command): bool => in_array('route:list', $command, true)));

    expect(array_map(fn (int $call): array => $this->runner->environments[$call], $listings))
        ->toBe([['APP_ROUTES_CACHE' => ApplicationRoutesStep::NO_ROUTES_CACHE], ['APP_ROUTES_CACHE' => ApplicationRoutesStep::NO_ROUTES_CACHE]]);
});

it('points the route listing at a route cache that does not exist', function (): void {
    putenv('APP_ROUTES_CACHE=' . ApplicationRoutesStep::NO_ROUTES_CACHE);

    try {
        expect($this->app->getCachedRoutesPath())->toBe($this->app->basePath(ApplicationRoutesStep::NO_ROUTES_CACHE))
            ->and(is_file($this->app->getCachedRoutesPath()))->toBeFalse();
    } finally {
        putenv('APP_ROUTES_CACHE');
    }
});

it('reports no clash when laraplate routes replace none of the application routes', function (): void {
    $routes = [
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'login', 'name' => 'login', 'action' => 'App\Http\Controllers\Auth\LoginController@show', 'middleware' => ['web'], 'path' => null],
    ];
    $enabled = [
        ...$routes,
        ['domain' => null, 'method' => 'POST', 'uri' => 'login', 'name' => 'core.login', 'action' => 'Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@store', 'middleware' => ['web'], 'path' => null],
        ['domain' => 'admin.example.test', 'method' => 'GET|HEAD', 'uri' => 'login', 'name' => 'admin.login', 'action' => 'Laraplate\Core\Http\Controllers\AuthController@login', 'middleware' => ['web'], 'path' => null],
    ];

    expect(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts($routes, $enabled))->toBe([]);
});

it('takes a package route laraplate moves for no clash, and still pairs another action that takes its name', function (): void {
    $route = static fn (string $method, string $uri, string $name, string $action): array => [
        'domain' => null, 'method' => $method, 'uri' => $uri, 'name' => $name, 'action' => $action, 'middleware' => ['web'], 'path' => null,
    ];
    // Before the install Horizon serves horizon/...; the published config/horizon.php moves it under the panel.
    $before = [
        $route('GET|HEAD', 'horizon/api/stats', 'horizon.stats.index', 'Laravel\Horizon\Http\Controllers\DashboardStatsController@index'),
        $route('GET|HEAD', 'horizon/{view?}', 'horizon.index', 'Laravel\Horizon\Http\Controllers\HomeController@index'),
        $route('GET|HEAD', 'reports', 'reports', 'App\Http\Controllers\ReportController@index'),
    ];
    $after = [
        $route('GET|HEAD', 'admin/health/horizon/api/stats', 'horizon.stats.index', 'Laravel\Horizon\Http\Controllers\DashboardStatsController@index'),
        $route('GET|HEAD', 'admin/health/horizon/{view?}', 'horizon.index', 'Laravel\Horizon\Http\Controllers\HomeController@index'),
        $route('GET|HEAD', 'reports', 'reports', 'App\Http\Controllers\ReportController@index'),
        $route('GET|HEAD', 'app/reports', 'reports', 'Laraplate\Core\Http\Controllers\ReportController@index'),
    ];

    expect(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts($before, $after))->toBe([[
        'application' => ['method' => 'GET|HEAD', 'uri' => 'reports', 'name' => 'reports', 'action' => 'App\Http\Controllers\ReportController@index'],
        'laraplate' => ['method' => 'GET|HEAD', 'uri' => 'app/reports', 'name' => 'reports', 'action' => 'Laraplate\Core\Http\Controllers\ReportController@index'],
    ]]);
});

it('pairs the routes of a real route collection by uri pattern, closures and actions laraplate registers included', function (): void {
    $this->sandbox->write('routes/web.php', <<<'PHP'
        <?php

        use Illuminate\Routing\Router;

        return static function (Router $router): void {
            $router->get('users/{user}', static fn (): string => 'user')->name('users.show');
            $router->get('admin', static fn (): string => 'admin')->name('admin');
            $router->get('horizon', static fn (): string => 'horizon')->name('horizon.index');
            $router->get('blog/{post}', static fn (): string => 'blog')->name('blog.show');
        };

        PHP);
    $this->sandbox->write('vendor/getlaraplate/laracore/routes/web.php', <<<'PHP'
        <?php

        use Illuminate\Routing\Router;

        return static function (Router $router): void {
            $router->get('users/{id}', static fn (): string => 'core user')->name('core.users.show');
        };

        PHP);
    // What php artisan route:list --json prints for a route collection: Laravel's own command on a router of its own.
    $listed = function (bool $laraplate): array {
        $router = new Illuminate\Routing\Router(new Illuminate\Events\Dispatcher($this->app), $this->app);
        (require $this->sandbox->path('routes/web.php'))($router);

        if ($laraplate) {
            (require $this->sandbox->path('vendor/getlaraplate/laracore/routes/web.php'))($router);
            $router->get('admin', Filament\Pages\Dashboard::class)->name('filament.admin.pages.dashboard');
            $router->get('horizon/{view?}', 'Laravel\Horizon\Http\Controllers\HomeController@index')->name('horizon.index');
        }

        $command = new Illuminate\Foundation\Console\RouteListCommand($router);
        $command->setLaravel($this->app);
        $output = new BufferedOutput();
        $command->run(new Symfony\Component\Console\Input\ArrayInput(['--json' => true]), $output);

        return json_decode($output->fetch(), true, flags: JSON_THROW_ON_ERROR);
    };
    $before = $listed(false);
    $after = $listed(true);
    $described = static fn (array $pairs): array => array_map(
        static fn (array $pair): string => implode(' / ', [implode(' ', $pair['application']), implode(' ', $pair['laraplate'])]),
        $pairs,
    );

    expect(array_column($before, 'path', 'uri'))->toMatchArray(['users/{user}' => 'routes/web.php:6'])
        ->and(array_column($after, 'path', 'uri'))->toMatchArray(['users/{id}' => 'vendor/getlaraplate/laracore/routes/web.php:6'])
        ->and($described(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts($before, $after)))->toEqualCanonicalizing([
            'GET|HEAD users/{user} users.show Closure / GET|HEAD users/{id} core.users.show Closure',
            'GET|HEAD admin admin Closure / GET|HEAD admin filament.admin.pages.dashboard Filament\Pages\Dashboard',
            'GET|HEAD horizon horizon.index Closure / GET|HEAD horizon/{view?} horizon.index Laravel\Horizon\Http\Controllers\HomeController@index',
        ])
        // A second run lists Laraplate's routes both times: those its closures and classes register are still paired.
        ->and($described(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts($after, $after)))->toBe([
            'GET|HEAD users/{user} users.show Closure / GET|HEAD users/{id} core.users.show Closure',
        ]);

    // With a route cache the first list gives a closure no path, which the second list, after route:clear, gives it:
    // the same route, never paired with itself.
    $cached = static fn (array $routes): array => array_map(static fn (array $route): array => [...$route, 'path' => null], $routes);

    expect(array_filter(array_column($cached($before), 'path')))->toBe([])
        ->and($described(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts($cached($before), $before)))->toBe([])
        ->and($described(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts($cached($before), $after)))->toEqualCanonicalizing([
            'GET|HEAD users/{user} users.show Closure / GET|HEAD users/{id} core.users.show Closure',
            'GET|HEAD admin admin Closure / GET|HEAD admin filament.admin.pages.dashboard Filament\Pages\Dashboard',
            'GET|HEAD horizon horizon.index Closure / GET|HEAD horizon/{view?} horizon.index Laravel\Horizon\Http\Controllers\HomeController@index',
        ])
        ->and($described(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts($cached($after), $after)))->toBe([
            'GET|HEAD users/{user} users.show Closure / GET|HEAD users/{id} core.users.show Closure',
        ]);

    // The listings never read a route cache, so an application closure that a Laraplate closure with the same method,
    // URI and name replaces keeps its file in the first list, and the pair is reported.
    $closure = static fn (string $path): array => ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'app/auth/reset-password', 'name' => 'password.reset', 'action' => 'Closure', 'middleware' => ['web'], 'path' => $path];

    expect($described(Laraplate\Core\Install\Steps\RouteConflictsStep::conflicts([$closure('routes/web.php:9')], [$closure('vendor/getlaraplate/laracore/app/Providers/RouteServiceProvider.php:116')])))->toBe([
        'GET|HEAD app/auth/reset-password password.reset Closure / GET|HEAD app/auth/reset-password password.reset Closure',
    ]);
});

it('warns and goes on when the routes cannot be listed', function (array $answers, string $when): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->runner->answers['route:list'] = $answers;

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain(sprintf('The routes could not be listed %s, so the clashes with Laraplate\'s routes were not checked. Run php artisan route:list to see them: it failed with exit code 1.', $when))
        ->assertSuccessful();
})->with([
    'before laraplate is enabled' => [[new ProcessResult(1, '', 'boom')], 'before Laraplate was enabled'],
    'after laraplate is enabled' => [[new ProcessResult(0, '[]'), new ProcessResult(1, '', 'boom')], 'after Laraplate was enabled'],
]);

it('migrates without interaction only with the migrate flag', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));

    // Pending migrations left unrun fail the run: the application cannot load its users until they ran.
    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('The migrations were not run: the run is not interactive. Run php artisan laraplate:install --migrate, or php artisan migrate.')
        ->expectsOutputToContain('Laraplate is not ready: the application does not work until this is done:')
        ->assertExitCode(1);

    expect($this->runner->commandsWith('migrate'))->toBe([]);

    $this->artisan('laraplate:install', [...$this->continue, '--migrate' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Ran the migrations')
        ->assertSuccessful();

    expect($this->runner->commandsWith('migrate'))->toBe([($this->artisanCommand)('migrate', '--force')]);
});

it('fails and repeats the consequence at the end when the migrations are declined on an application with users', function (): void {
    ($this->configured)();
    ($this->stockUsersTable)(['Ada Lovelace']);
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));

    $this->artisan('laraplate:install', $this->continue)
        ->expectsOutputToContain('The users table has rows. Put the application down (php artisan down) before you go on')
        ->expectsConfirmation('Run php artisan migrate --force now?', 'no')
        ->expectsOutputToContain('Laraplate is not ready: the application does not work until this is done:')
        ->expectsOutputToContain('Until then the application cannot load its users')
        ->assertExitCode(1);

    expect($this->runner->commandsWith('migrate'))->toBe([]);
});

it('masks the connection details of a database error that stops the run, as the preflight does', function (): void {
    $database = (string) DB::connection()->getConfig('database');
    $this->app->instance(ModuleDependencies::class, new Laraplate\Core\Tests\Stubs\Install\ThrowingModuleDependencies(new Illuminate\Database\QueryException(
        'sqlite',
        'select * from core_modules',
        [],
        new PDOException("SQLSTATE[HY000]: General error: database {$database} is locked"),
    )));
    $output = new BufferedOutput();

    $exitCode = Artisan::call('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true], $output);
    $printed = $output->fetch();

    expect($database)->not->toBe('')
        ->and($exitCode)->toBe(1)
        ->and($printed)->toContain('SQLSTATE[HY000]: General error: database *** is locked')
        ->and($printed)->not->toContain('Connection: sqlite')
        ->and($printed)->not->toContain('select * from core_modules');
});

it('stops when the migrations fail', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate'] = new ProcessResult(1, "Running migrations.\n", "SQLSTATE: table exists\n");
    $output = new BufferedOutput();

    $exitCode = Artisan::call('laraplate:install', [...$this->continue, '--migrate' => true, '--no-interaction' => true], $output);
    $printed = $output->fetch();

    // The child's error output was streamed as it came: the failure names the exit code and does not repeat it.
    expect($exitCode)->toBe(1)
        ->and($printed)->toContain('php artisan migrate --force failed with exit code 1. Its output is above.')
        ->and(mb_substr_count($printed, 'SQLSTATE: table exists'))->toBe(1)
        ->and(mb_strpos($printed, 'SQLSTATE: table exists'))->toBeLessThan(mb_strpos($printed, 'failed with exit code 1'));
});

it('reads the pending migrations from the exit code of migrate status', function (ProcessResult $status, bool $migrated): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate:status'] = $status;

    $this->artisan('laraplate:install', [...$this->continue, '--migrate' => true, '--no-interaction' => true])
        ->expectsOutputToContain($migrated ? 'Ran the migrations' : 'Nothing to migrate')
        ->assertSuccessful();

    expect($this->runner->commandsWith('migrate'))->toBe($migrated ? [($this->artisanCommand)('migrate', '--force')] : []);
})->with([
    'none pending, in another language' => [new ProcessResult(0, "\n   INFO  Nessuna migrazione in sospeso.\n\n"), false],
    'none pending, nothing printed' => [new ProcessResult(0), false],
    'pending' => [new ProcessResult(1, "  2024_03_30_150000_integrate_users_table .... Pending\n"), true],
    'no migration table' => [new ProcessResult(1, '', "   ERROR  Migration table not found.\n"), true],
]);

it('needs the patch user flag without interaction', function (): void {
    ($this->configured)();
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('+class User extends CoreUser')
        ->expectsOutputToContain('app/Models/User.php was not changed: the run is not interactive. Run php artisan laraplate:install --patch-user')
        ->assertExitCode(1);

    expect($this->sandbox->hash())->toBe($before)
        ->and($this->runner->calls)->toBe([]);

    $this->artisan('laraplate:install', [...$this->continue, '--patch-user' => true, '--no-interaction' => true])
        ->expectsOutputToContain('+class User extends CoreUser')
        ->expectsOutputToContain('Changed app/Models/User.php')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('app/Models/User.php')))->toContain('class User extends CoreUser');
});

it('needs an interactive yes for a model change it cannot merge, also with the patch user flag', function (): void {
    ($this->configured)();
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('BuiltCasts'));
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', [...$this->continue, '--patch-user' => true, '--no-interaction' => true])
        ->expectsOutputToContain('App\Models\User overrides casts of Core\'s User, which the change cannot merge')
        ->expectsOutputToContain('+class User extends CoreUser')
        ->expectsOutputToContain('app/Models/User.php was not changed: App\Models\User overrides casts of Core\'s User, which the change cannot merge, so it needs a yes in an interactive run.')
        ->assertExitCode(1);

    expect($this->sandbox->hash())->toBe($before)
        ->and($this->runner->calls)->toBe([]);

    $this->artisan('laraplate:install', [...$this->continue, '--patch-user' => true])
        ->expectsOutputToContain('App\Models\User overrides casts of Core\'s User, which the change cannot merge')
        ->expectsConfirmation('Apply this change to app/Models/User.php?', 'yes')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('app/Models/User.php')))->toContain('class User extends CoreUser')
        ->and(file_get_contents($this->sandbox->path('app/Models/User.php')))->toContain('return $casts;');
});

it('stops on a model it cannot patch safely and prints the change to make', function (array $options): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', "<?php\n\nnamespace App\\Models;\n\nuse Illuminate\\Database\\Eloquent\\Model;\n\nclass User extends Model {}\n");
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', [...$this->continue, ...$options])
        ->expectsOutputToContain('app/Models/User.php cannot be patched safely: the class extends Illuminate\Database\Eloquent\Model, not Illuminate\Foundation\Auth\User.')
        ->expectsOutputToContain('use Laraplate\Core\Models\User as CoreUser;')
        ->expectsOutputToContain('class User extends CoreUser')
        ->assertExitCode(1);

    expect($this->sandbox->hash())->toBe($before)
        ->and($this->runner->calls)->toBe([]);
})->with([
    'interactive' => [[]],
    'not interactive, with the flag' => [['--patch-user' => true, '--no-interaction' => true]],
]);

it('stops when the user change is declined', function (): void {
    ($this->configured)();
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Apply this change to app/Models/User.php?', 'no')
        ->expectsOutputToContain('app/Models/User.php was not changed. Laraplate cannot be enabled until App\Models\User extends Laraplate\Core\Models\User')
        ->assertExitCode(1);

    expect($this->sandbox->hash())->toBe($before);
});

it('changes nothing on a second run', function (): void {
    $this->facts->installedPackages = [];

    $this->artisan('laraplate:install', ['--modules' => 'cms'])
        ->expectsConfirmation('Run this command now?', 'yes')
        ->assertSuccessful();

    $this->facts->installedPackages = ['getlaraplate/laracore', 'getlaraplate/laracms'];

    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Apply this change to app/Models/User.php?', 'yes')
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'yes')
        ->expectsConfirmation('Apply this change to composer.json?', 'yes')
        ->expectsConfirmation('Run php artisan migrate --force now?', 'yes')
        ->assertSuccessful();

    // The migrations ran: the next status reports none pending.
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->runner->calls = [];
    $before = $this->sandbox->hash();

    // No expected question: any prompt fails the command.
    $this->artisan('laraplate:install', ['--modules' => 'cms'])
        ->expectsOutputToContain('Every chosen package is already installed.')
        ->expectsOutputToContain('Nothing to migrate')
        ->assertSuccessful();

    expect($this->sandbox->hash())->toBe($before)
        ->and($this->runner->commandsWith('composer'))->toBe([])
        ->and(array_column($this->runner->calls, 'command'))->toBe([
            ($this->artisanCommand)('route:list', '--json'),
            ($this->artisanCommand)('config:clear'),
            ($this->artisanCommand)('route:clear'),
            ($this->artisanCommand)('filament:assets'),
            ($this->artisanCommand)('route:list', '--json'),
            ($this->artisanCommand)('migrate:status', '--pending=1', '--no-ansi'),
        ]);
});

it('leaves files and database unchanged under pretend', function (): void {
    ($this->stockUsersTable)(['Ada Lovelace', 'Ada Lovelace', 'Grace Hopper']);
    $snapshot = static fn (): array => [
        'tables' => collect(Schema::getTables())->pluck('name')->sort()->values()->all(),
        'users' => Schema::getColumns('users'),
        'indexes' => Schema::getIndexes('users'),
        'rows' => DB::table('users')->count(),
        'data' => DB::table('users')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
    ];
    $before = $this->sandbox->hash();
    $database = $snapshot();

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--pretend' => true])
        ->expectsOutputToContain('+++ b/app/Models/User.php')
        ->expectsOutputToContain('+class User extends CoreUser')
        ->expectsOutputToContain('+++ b/config/modules.php')
        ->expectsOutputToContain('The users table has 3 rows without a username')
        ->expectsOutputToContain('The clashes between the application\'s routes and Laraplate\'s are checked on a real run')
        ->expectsOutputToContain('Would run, when migrations are pending: php artisan migrate --force')
        ->expectsOutputToContain('Pretend run: nothing was written.')
        ->assertSuccessful();

    expect($this->sandbox->hash())->toBe($before)
        ->and($snapshot())->toBe($database)
        ->and($this->runner->calls)->toBe([]);
});

it('asks to migrate with no as the default when existing users get a username, else yes', function (array $names, bool $default): void {
    if ($names !== []) {
        ($this->stockUsersTable)($names);
    }

    $asked = [];
    Laravel\Prompts\Prompt::fallbackWhen(true);
    Laravel\Prompts\ConfirmPrompt::fallbackUsing(static function (Laravel\Prompts\ConfirmPrompt $prompt) use (&$asked): bool {
        $asked[$prompt->label] = $prompt->default;

        return $prompt->default;
    });
    $output = new Illuminate\Console\OutputStyle(new Symfony\Component\Console\Input\ArrayInput([]), new BufferedOutput());
    $step = new Laraplate\Core\Install\Steps\MigrateStep(new Laraplate\Core\Install\InstallConsole($output, true), $this->runner, $this->sandbox->path(), DB::connection(), false);

    $step->plan(new Laraplate\Core\Install\InstallReport());
    $step->apply();

    expect($asked)->toBe(['Run php artisan migrate --force now?' => $default])
        ->and($this->runner->commandsWith('migrate') !== [])->toBe($default);
})->with([
    'users to fill' => [['Ada Lovelace'], false],
    'no user to fill' => [[], true],
]);

it('refuses without interaction to rebase a model that makes nothing mass-assignable', function (): void {
    ($this->configured)();
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->sandbox->write('app/Models/User.php', str_replace(
        "    protected \$fillable = [\n        'name',\n        'email',\n        'password',\n        'nickname',\n    ];",
        '    protected $fillable = [];',
        InstallSandbox::userModel('Properties'),
    ));
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', [...$this->continue, '--patch-user' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Its fillable or guarded list decides what is mass-assignable instead of Core\'s fillable columns')
        ->expectsOutputToContain('app/Models/User.php was not changed: App\Models\User overrides fillable of Core\'s User, which the change cannot merge, so it needs a yes in an interactive run.')
        ->assertExitCode(1);

    expect($this->sandbox->hash())->toBe($before);
});
