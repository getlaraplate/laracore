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
    $this->runner = new FakeProcessRunner();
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
        ->expectsOutputToContain('App\Models\User defines casts, which Core\'s User defines too')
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
            ($this->artisanCommand)('config:clear'),
            ($this->artisanCommand)('route:list', '--json'),
            ($this->artisanCommand)('migrate:status', '--pending', '--no-ansi'),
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
        ->expectsOutputToContain('App\Models\User defines casts, fillable, which Core\'s User defines too')
        ->expectsConfirmation('Apply this change to app/Models/User.php?', 'yes');

    if ($auth !== $expected) {
        $command->expectsOutputToContain("+            'model' => \\App\\Models\\User::class,")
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
        str_replace("env('AUTH_MODEL', User::class)", '\App\Models\User::class', $stockAuth),
    ],
]);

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

it('reports routes that clash with laraplate routes', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->runner->answers['route:list'] = new ProcessResult(0, json_encode([
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'login', 'name' => 'login', 'action' => 'App\Http\Controllers\Auth\LoginController@show', 'middleware' => ['web'], 'path' => null],
        ['domain' => null, 'method' => 'POST', 'uri' => 'logout', 'name' => 'logout', 'action' => 'App\Http\Controllers\Auth\LoginController@logout', 'middleware' => ['web'], 'path' => null],
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'dashboard', 'name' => 'dashboard', 'action' => 'Closure', 'middleware' => ['web'], 'path' => 'routes/web.php:5'],
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'livewire/livewire.js', 'name' => null, 'action' => 'Closure', 'middleware' => [], 'path' => 'vendor/livewire/livewire/src/LivewireServiceProvider.php:40'],
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'login', 'name' => 'login', 'action' => 'Laraplate\Core\Http\Controllers\AuthController@login', 'middleware' => ['web'], 'path' => null],
        ['domain' => null, 'method' => 'POST', 'uri' => 'app/auth/logout', 'name' => 'logout', 'action' => 'Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@destroy', 'middleware' => ['web'], 'path' => null],
        ['domain' => null, 'method' => 'POST', 'uri' => 'dashboard', 'name' => 'core.dashboard', 'action' => 'Laraplate\Core\Http\Controllers\DashboardController@store', 'middleware' => ['web'], 'path' => null],
        ['domain' => null, 'method' => 'GET|HEAD', 'uri' => 'livewire/livewire.js', 'name' => null, 'action' => 'Laraplate\Core\Http\Controllers\AssetController@show', 'middleware' => [], 'path' => null],
    ], JSON_THROW_ON_ERROR));

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('These application routes share a method and URI, or a name, with a Laraplate route')
        ->expectsOutputToContain('GET|HEAD login name login (App\Http\Controllers\Auth\LoginController@show)  clashes with  GET|HEAD login name login (Laraplate\Core\Http\Controllers\AuthController@login)')
        ->expectsOutputToContain('POST logout name logout (App\Http\Controllers\Auth\LoginController@logout)  clashes with  POST app/auth/logout name logout (Laravel\Fortify\Http\Controllers\AuthenticatedSessionController@destroy)')
        ->doesntExpectOutputToContain('GET|HEAD dashboard name dashboard (Closure)  clashes with')
        ->doesntExpectOutputToContain('livewire/livewire.js (Closure)')
        ->assertSuccessful();

    expect($this->runner->commandsWith('route:list'))->toBe([($this->artisanCommand)('route:list', '--json')]);
});

it('warns and goes on when the routes cannot be listed', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate:status'] = $this->noPendingMigrations;
    $this->runner->answers['route:list'] = new ProcessResult(1, '', 'boom');

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('The routes could not be listed, so the clashes with Laraplate\'s routes were not checked.')
        ->assertSuccessful();
});

it('migrates without interaction only with the migrate flag', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('The migrations were not run: the run is not interactive. Run php artisan laraplate:install --migrate, or php artisan migrate.')
        ->assertSuccessful();

    expect($this->runner->commandsWith('migrate'))->toBe([]);

    $this->artisan('laraplate:install', [...$this->continue, '--migrate' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Ran the migrations')
        ->assertSuccessful();

    expect($this->runner->commandsWith('migrate'))->toBe([($this->artisanCommand)('migrate', '--force')]);
});

it('stops when the migrations fail', function (): void {
    ($this->configured)();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->runner->answers['migrate'] = new ProcessResult(1, '', 'SQLSTATE: table exists');

    $this->artisan('laraplate:install', [...$this->continue, '--migrate' => true, '--no-interaction' => true])
        ->expectsOutputToContain('php artisan migrate --force failed with exit code 1: SQLSTATE: table exists')
        ->assertExitCode(1);
});

it('needs the patch user flag without interaction', function (): void {
    ($this->configured)();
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
            ($this->artisanCommand)('config:clear'),
            ($this->artisanCommand)('route:list', '--json'),
            ($this->artisanCommand)('migrate:status', '--pending', '--no-ansi'),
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
        ->expectsOutputToContain('Would run: php artisan route:list --json')
        ->expectsOutputToContain('Would run, when migrations are pending: php artisan migrate --force')
        ->expectsOutputToContain('Pretend run: nothing was written.')
        ->assertSuccessful();

    expect($this->sandbox->hash())->toBe($before)
        ->and($snapshot())->toBe($database)
        ->and($this->runner->calls)->toBe([]);
});
