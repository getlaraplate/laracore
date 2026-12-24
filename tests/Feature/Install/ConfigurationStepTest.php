<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\DatabaseConnectionNotice;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\PhpArraySource;
use Laraplate\Core\Install\ProcessResult;
use Laraplate\Core\Tests\Stubs\Install\FakeModuleDependencies;
use Laraplate\Core\Tests\Stubs\Install\FakePlatformFacts;
use Laraplate\Core\Tests\Stubs\Install\FakeProcessRunner;
use Laraplate\Core\Tests\Support\InstallSandbox;
use Symfony\Component\Console\Output\BufferedOutput;

beforeEach(function (): void {
    $this->nwidartConfig = base_path('vendor/nwidart/laravel-modules/config/config.php');
    $this->sandbox = InstallSandbox::create();
    // These tests are about the configuration: the user model is already rebased and no migration is pending.
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->core = dirname(__DIR__, 3);
    $this->runner = new FakeProcessRunner(answers: [
        'migrate:status' => new ProcessResult(0, "\n   INFO  No pending migrations.\n\n"),
        'route:list' => new ProcessResult(0, '[]'),
    ]);
    // The child processes of a run that changes nothing but the configuration: the routes listed before and after
    // the module scan is enabled, the caches cleared, the assets of the panel the run enables published, and no
    // migration is pending.
    $this->childCommands = [
        [PHP_BINARY, $this->sandbox->path('artisan'), 'route:list', '--json'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'config:clear'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'route:clear'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'filament:assets'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'route:list', '--json'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'migrate:status', '--pending=1', '--no-ansi'],
    ];
    $this->app->instance(PlatformFacts::class, new FakePlatformFacts(installedPackages: ['getlaraplate/laracore', 'getlaraplate/laracms']));
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new FakeModuleDependencies);

    // A module checkout whose directory name differs from its module name.
    $this->sandbox->write('Modules/Cms/composer.json', '{"name":"getlaraplate/laracms"}');
    $this->sandbox->write('Modules/Cms/module.json', '{"name":"CMS"}');
    $this->sandbox->write('composer.json', <<<'JSON'
        {
            "name": "acme/shop",
            "require": {
                "php": "^8.5"
            },
            "scripts": {
                "post-autoload-dump": [
                    "@php artisan filament:upgrade"
                ],
                "post-update-cmd": [
                    "@php artisan vendor:publish --tag=laravel-assets --ansi --force"
                ]
            }
        }

        JSON);

    $this->continue = ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/laracms'];
    $this->template = fn (string $file): string => (string) file_get_contents($this->core . '/resources/install/config/' . $file);
    $this->stockModulesConfig = (string) file_get_contents($this->nwidartConfig);
    $this->sandbox->write('bootstrap/app.php', "<?php\n\n\$middleware->throttleWithRedis();\n\$middleware->web(append: ['auth.session']);\n");
});

afterEach(function (): void {
    $this->sandbox->destroy();
});

it('publishes the missing templates', function (): void {
    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'yes')
        ->expectsOutputToContain('Published config/horizon.php')
        ->assertSuccessful();

    foreach (['modules.php', 'filament-modules.php', 'horizon.php'] as $file) {
        expect(file_get_contents($this->sandbox->path('config/' . $file)))->toBe(($this->template)($file));
    }

    $laraplate = require $this->sandbox->path('config/laraplate.php');

    expect($laraplate['panel']['enabled'])->toBeTrue()
        ->and($laraplate['panel']['default'])->toBeTrue()
        ->and(file_get_contents($this->sandbox->path('config/laraplate.php')))
        ->toBe(str_replace(["'enabled' => false,", "'default' => false,"], ["'enabled' => true,", "'default' => true,"], (string) file_get_contents($this->core . '/config/laraplate.php')));
});

it('publishes the panel disabled when the user declines it', function (): void {
    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'no')
        ->assertSuccessful();

    expect((require $this->sandbox->path('config/laraplate.php'))['panel'])->toMatchArray(['enabled' => false, 'default' => false]);
});

it('asks for the default panel and warns when an application panel has the same id', function (): void {
    $this->sandbox->write('app/Providers/Filament/AdminPanelProvider.php', <<<'PHP'
        <?php

        namespace App\Providers\Filament;

        use Filament\Panel;
        use Filament\PanelProvider;

        class AdminPanelProvider extends PanelProvider
        {
            public function panel(Panel $panel): Panel
            {
                return $panel->default()->id('admin')->path('admin');
            }
        }
        PHP);

    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'yes')
        ->expectsOutputToContain('app/Providers/Filament/AdminPanelProvider.php already registers a panel with the id "admin"')
        ->expectsConfirmation('The application has its own panel. Make the Laraplate panel the default one?', 'no')
        ->assertSuccessful();

    expect((require $this->sandbox->path('config/laraplate.php'))['panel'])->toMatchArray(['enabled' => true, 'default' => false]);
});

it('never overwrites an existing config file', function (): void {
    $files = [
        'config/horizon.php' => "<?php\n\nreturn ['path' => 'horizon'];\n",
        'config/filament-modules.php' => "<?php\n\nreturn ['mode' => 'plugins', 'auto-register-plugins' => false];\n",
        'config/laraplate.php' => "<?php\n\nreturn ['panel' => ['enabled' => false]];\n",
    ];

    foreach ($files as $path => $contents) {
        $this->sandbox->write($path, $contents);
    }

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('config/horizon.php differs from Laraplate\'s template. Laraplate needs these keys as the template sets them: domain, path, use')
        ->expectsOutputToContain('config/filament-modules.php differs from Laraplate\'s template. Laraplate needs these keys as the template sets them: mode, clusters, panels')
        ->assertSuccessful();

    foreach ($files as $path => $contents) {
        expect(file_get_contents($this->sandbox->path($path)))->toBe($contents);
    }
});

it('asks before enabling the scan in an existing modules config', function (): void {
    $this->sandbox->write('config/modules.php', $this->stockModulesConfig);
    $this->sandbox->write('config/laraplate.php', (string) file_get_contents($this->core . '/config/laraplate.php'));

    $this->artisan('laraplate:install', $this->continue)
        ->expectsOutputToContain("-        'enabled' => false,")
        ->expectsOutputToContain("+            base_path('vendor/getlaraplate/*'),")
        ->expectsConfirmation('Apply this change to config/modules.php?', 'no')
        ->expectsOutputToContain('config/modules.php was not changed')
        ->expectsOutputToContain('Laraplate is not set up: config/modules.php does not scan vendor/getlaraplate')
        ->assertExitCode(1);

    // Without the scan the run stops before the statuses, the caches and the migrations.
    expect(file_get_contents($this->sandbox->path('config/modules.php')))->toBe($this->stockModulesConfig)
        ->and(file_exists($this->sandbox->path('modules_statuses.json')))->toBeFalse()
        ->and(array_column($this->runner->calls, 'command'))->toBe([[PHP_BINARY, $this->sandbox->path('artisan'), 'route:list', '--json']]);
});

it('goes on when a declined change of the modules config leaves the scan as it is', function (): void {
    $this->sandbox->write('config/modules.php', str_replace("base_path('vendor/getlaraplate/laracore/stubs')", "base_path('stubs/modules')", ($this->template)('modules.php')));

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('config/modules.php was not changed: the run is not interactive.')
        ->doesntExpectOutputToContain('Laraplate is not set up')
        ->assertSuccessful();
});

it('narrows the scan to vendor getlaraplate', function (): void {
    $this->sandbox->write('config/modules.php', str_replace('<?php', "<?php\n\n// Configuração dos módulos", $this->stockModulesConfig));
    $this->sandbox->write('config/laraplate.php', (string) file_get_contents($this->core . '/config/laraplate.php'));

    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Apply this change to config/modules.php?', 'yes')
        ->assertSuccessful();

    $written = (string) file_get_contents($this->sandbox->path('config/modules.php'));
    $config = require $this->sandbox->path('config/modules.php');
    $template = require $this->core . '/resources/install/config/modules.php';

    expect($config['scan'])->toBe(['enabled' => true, 'paths' => [$this->sandbox->path('vendor/getlaraplate/*')]])
        ->and($config['activator'])->toBe($template['activator'])
        ->and($config['activators'])->toBe($template['activators'])
        ->and($config['stubs'])->toBe($template['stubs'])
        ->and($config['paths'])->toBe((require $this->nwidartConfig)['paths'])
        ->and($written)->not->toContain("base_path('vendor/*/*')")
        ->and($written)->toContain("'namespace' => 'Modules',")
        ->and($written)->toStartWith("<?php\n\n// Configuração dos módulos");

    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', $this->continue)->assertSuccessful();

    expect($this->sandbox->hash())->toBe($before);
});

it('keeps application entries in the statuses file', function (): void {
    $this->sandbox->write('modules_statuses.json', json_encode(['Blog' => true, 'CMS' => false], JSON_PRETTY_PRINT));

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('modules_statuses.json')))
        ->toBe(json_encode(['Blog' => true, 'CMS' => true, 'Core' => true], JSON_PRETTY_PRINT));
});

it('writes the statuses file where the application modules config puts it', function (): void {
    $this->sandbox->write('config/modules.php', str_replace("base_path('modules_statuses.json')", "base_path('custom-statuses.json')", ($this->template)('modules.php')));

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->sandbox->path('custom-statuses.json')), true))->toBe(['Core' => true, 'CMS' => true])
        ->and(file_exists($this->sandbox->path('modules_statuses.json')))->toBeFalse();
});

it('asks before adding the composer scripts', function (): void {
    $composer = <<<'JSON'
        {
          "name": "acme/shop",
          "description": "Négoce et café",
          "require": {"php": "^8.5"},
          "scripts": {
            "post-autoload-dump": [
              "Illuminate\\Foundation\\ComposerScripts::postAutoloadDump",
              "@php artisan package:discover --ansi"
            ],
            "post-update-cmd": ["@php artisan horizon:publish"]
          },
          "extra": {"laravel": {"dont-discover": []}}
        }

        JSON;
    $this->sandbox->write('composer.json', $composer);

    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'yes')
        ->expectsOutputToContain('+      "@php artisan filament:upgrade"')
        ->expectsConfirmation('Apply this change to composer.json?', 'no')
        ->expectsOutputToContain('composer.json was not changed')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('composer.json')))->toBe($composer);

    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Apply this change to composer.json?', 'yes')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('composer.json')))->toBe(str_replace(
        ["\"@php artisan package:discover --ansi\"\n", '["@php artisan horizon:publish"]'],
        ["\"@php artisan package:discover --ansi\",\n      \"@php artisan filament:upgrade\"\n", '["@php artisan horizon:publish", "@php artisan vendor:publish --tag=laravel-assets --ansi --force"]'],
        $composer,
    ));
});

it('rewrites a composer file without the script lists whole and says so', function (): void {
    $this->sandbox->write('composer.json', '{"name":"acme/shop","require":{"php":"^8.5"},"autoload":{"psr-4":{}},"scripts":{"post-update-cmd":"@php artisan horizon:publish"}}' . "\n");

    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'yes')
        ->expectsOutputToContain('composer.json is rewritten whole')
        ->expectsConfirmation('Apply this change to composer.json?', 'yes')
        ->assertSuccessful();

    $written = (string) file_get_contents($this->sandbox->path('composer.json'));

    expect(json_decode($written, true)['scripts'])->toBe([
        'post-update-cmd' => ['@php artisan horizon:publish', '@php artisan vendor:publish --tag=laravel-assets --ansi --force'],
        'post-autoload-dump' => ['@php artisan filament:upgrade'],
    ])->and($written)->toContain('"psr-4": {}');
});

it('changes no existing file without interaction and says what to do instead', function (): void {
    $this->sandbox->write('config/modules.php', ($this->template)('modules.php'));
    $this->sandbox->write('composer.json', '{"name":"acme/shop"}' . "\n");

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('+        "post-autoload-dump": [')
        ->expectsOutputToContain('composer.json was not changed: the run is not interactive.')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('composer.json')))->toBe('{"name":"acme/shop"}' . "\n")
        ->and(file_exists($this->sandbox->path('config/horizon.php')))->toBeTrue()
        ->and(json_decode((string) file_get_contents($this->sandbox->path('modules_statuses.json')), true))->toBe(['Core' => true, 'CMS' => true])
        ->and(array_column($this->runner->calls, 'command'))->toBe($this->childCommands);
});

it('stops with a failure when the scan cannot be enabled without interaction', function (): void {
    $this->sandbox->write('config/modules.php', $this->stockModulesConfig);

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true, '--migrate' => true])
        ->expectsOutputToContain("+        'enabled' => true,")
        ->expectsOutputToContain('config/modules.php was not changed: the run is not interactive.')
        ->expectsOutputToContain('Laraplate is not set up: config/modules.php does not scan vendor/getlaraplate')
        ->assertExitCode(1);

    expect(file_get_contents($this->sandbox->path('config/modules.php')))->toBe($this->stockModulesConfig)
        ->and(file_exists($this->sandbox->path('config/horizon.php')))->toBeTrue()
        ->and($this->runner->commandsWith('migrate'))->toBe([]);
});

it('stops when the scan of an existing modules config cannot be changed', function (string $shape, array $options): void {
    $modules = match ($shape) {
        'a returned variable' => "<?php\n\n\$config = require '" . $this->nwidartConfig . "';\n\nreturn \$config;\n",
        'a spread scan' => "<?php\n\nreturn [\n    ...['scan' => ['enabled' => false, 'paths' => []]],\n    'activator' => 'file',\n];\n",
    };
    $this->sandbox->write('config/modules.php', $modules);
    $this->sandbox->write('config/laraplate.php', (string) file_get_contents($this->core . '/config/laraplate.php'));

    // No question is expected: the change that leaves the scan off is not offered.
    $this->artisan('laraplate:install', [...$this->continue, ...$options])
        ->expectsOutputToContain('Laraplate is not set up: config/modules.php does not scan vendor/getlaraplate, and its scan item cannot be changed automatically.')
        ->expectsOutputToContain($this->core . '/resources/install/config/modules.php')
        ->assertExitCode(1);

    expect(file_get_contents($this->sandbox->path('config/modules.php')))->toBe($modules)
        ->and(file_exists($this->sandbox->path('modules_statuses.json')))->toBeFalse()
        ->and(array_column($this->runner->calls, 'command'))->toBe([[PHP_BINARY, $this->sandbox->path('artisan'), 'route:list', '--json']]);
})->with([
    'a returned variable' => ['a returned variable'],
    'a spread scan' => ['a spread scan'],
])->with([
    'not interactive' => [['--no-interaction' => true]],
    'interactive' => [[]],
]);

it('creates Modules, deletes the modules cache and clears the configuration in a child process', function (): void {
    $this->sandbox->write('bootstrap/cache/modules.php', "<?php\n\nreturn [];\n");

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore', '--no-interaction' => true])->assertSuccessful();

    expect(is_dir($this->sandbox->path('Modules')))->toBeTrue()
        ->and(file_exists($this->sandbox->path('bootstrap/cache/modules.php')))->toBeFalse()
        ->and($this->runner->calls)->toBe(array_map(fn (array $command): array => ['command' => $command, 'cwd' => $this->sandbox->path()], $this->childCommands));
});

it('asks for php artisan optimize again when it clears a cached configuration or route list', function (?string $cached): void {
    if ($cached !== null) {
        $this->sandbox->write($cached, "<?php\n\nreturn [];\n");
    }

    $output = new BufferedOutput();
    $exitCode = Artisan::call('laraplate:install', [...$this->continue, '--no-interaction' => true], $output);
    $printed = $output->fetch();
    $reminder = 'The application ran with a cached configuration or route list, which this run cleared. Run php artisan optimize again once the install is done';

    // Printed when the caches are cleared, and repeated when the run ends.
    expect($exitCode)->toBe(0)
        ->and(mb_substr_count($printed, $reminder))->toBe($cached === null ? 0 : 2)
        ->and(str_contains($printed, 'Laraplate is installed, with this left to do:'))->toBe($cached !== null);
})->with([
    'a cached configuration' => ['bootstrap/cache/config.php'],
    'a cached route list' => ['bootstrap/cache/routes-v7.php'],
    'no cache' => [null],
]);

it('fails when the configuration cannot be cleared', function (): void {
    $this->runner = new FakeProcessRunner(answers: ['config:clear' => new ProcessResult(1, '', 'broken config'), 'route:list' => new ProcessResult(0, '[]')]);
    $this->app->instance(ProcessRunner::class, $this->runner);

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('php artisan config:clear failed with exit code 1: broken config')
        ->assertExitCode(1);
});

it('fails when the route cache cannot be cleared', function (): void {
    $this->runner->answers['route:clear'] = new ProcessResult(1, 'stale route cache');

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('php artisan route:clear failed with exit code 1: stale route cache')
        ->assertExitCode(1);

    expect($this->runner->commandsWith('filament:assets'))->toBe([])
        ->and($this->runner->commandsWith('migrate:status'))->toBe([]);
});

it('publishes the panel assets only when the application config enables the panel', function (string $laraplate, bool $published): void {
    $this->sandbox->write('config/laraplate.php', $laraplate);

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->assertSuccessful();

    $commands = array_column($this->runner->calls, 'command');

    expect($this->runner->commandsWith('filament:assets'))->toBe($published ? [[PHP_BINARY, $this->sandbox->path('artisan'), 'filament:assets']] : [])
        ->and(array_search([PHP_BINARY, $this->sandbox->path('artisan'), 'route:clear'], $commands, true))
        ->toBeGreaterThan(array_search([PHP_BINARY, $this->sandbox->path('artisan'), 'config:clear'], $commands, true));
})->with([
    'enabled' => ["<?php

return ['panel' => ['enabled' => true, 'id' => 'admin']];
", true],
    'disabled' => ["<?php

return ['panel' => ['enabled' => false]];
", false],
    'no panel key' => ['<?php

return [];
', false],
]);

it('does not publish the panel assets when the user declines the panel', function (): void {
    $this->artisan('laraplate:install', $this->continue)
        ->expectsConfirmation('Enable the Laraplate backoffice panel?', 'no')
        ->assertSuccessful();

    expect($this->runner->commandsWith('filament:assets'))->toBe([]);
});

it('warns and goes on when the panel assets cannot be published', function (): void {
    $this->runner->answers['filament:assets'] = new ProcessResult(1, '', 'public is not writable');

    $this->withoutMockingConsoleOutput();

    $exitCode = $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true]);
    $output = Artisan::output();
    $warning = 'The panel assets were not published: php artisan filament:assets failed with exit code 1: public is not writable. Run it again once the error is fixed.';
    $closing = 'Laraplate is installed, with this left to do:';

    // The warning is printed where it happens and again when the run ends, after the output of the later steps.
    expect($exitCode)->toBe(0)
        ->and(mb_substr_count($output, $warning))->toBe(2)
        ->and(mb_strpos($output, $closing))->toBeGreaterThan(mb_strpos($output, $warning))
        ->and(mb_strrpos($output, $warning))->toBeGreaterThan(mb_strpos($output, $closing))
        ->and($this->runner->commandsWith('migrate:status'))->toHaveCount(1);
});

it('prints the bootstrap app lines the application has not added', function (): void {
    $this->sandbox->write('bootstrap/app.php', "<?php\n\nreturn Application::configure(basePath: dirname(__DIR__))->create();\n");

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('if (! app()->runningUnitTests()) {')
        ->expectsOutputToContain('$middleware->throttleWithRedis();')
        ->expectsOutputToContain("\$middleware->web(append: ['auth.session']);")
        ->assertSuccessful();

    $this->sandbox->write('bootstrap/app.php', "<?php\n\n\$middleware->throttleWithRedis();\n\$middleware->web(append: ['auth.session']);\n");

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->doesntExpectOutputToContain('$middleware->throttleWithRedis();')
        ->assertSuccessful();
});

it('prints the database entries a default store on a laraplate connection needs', function (): void {
    config(['cache.default' => 'redis', 'cache.stores.redis' => ['driver' => 'redis', 'connection' => 'cache']]);
    $this->sandbox->write('config/database.php', "<?php\n\nreturn ['connections' => [], 'redis' => ['default' => []]];\n");

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('The default cache store uses the Redis connection "cache"')
        ->expectsOutputToContain("'database' => env('REDIS_CACHE_DB', '1'),")
        ->assertSuccessful();

    $this->sandbox->write('config/database.php', "<?php\n\nreturn ['connections' => [], 'redis' => ['cache' => []]];\n");

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->doesntExpectOutputToContain('The default cache store uses the Redis connection "cache"')
        ->assertSuccessful();
});

it('writes nothing under pretend', function (): void {
    $this->sandbox->write('config/modules.php', $this->stockModulesConfig);
    $this->sandbox->write('composer.json', '{"name":"acme/shop"}' . "\n");
    $this->sandbox->write('bootstrap/cache/modules.php', "<?php\n\nreturn [];\n");
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--pretend' => true])
        ->expectsOutputToContain('+++ b/config/horizon.php')
        ->expectsOutputToContain("+        'enabled' => true,")
        ->expectsOutputToContain('+++ b/modules_statuses.json')
        ->expectsOutputToContain('+++ b/composer.json')
        ->expectsOutputToContain('Would run: php artisan config:clear')
        ->expectsOutputToContain('Would run: php artisan route:clear')
        ->expectsOutputToContain('Would run, when the Laraplate panel is enabled in config/laraplate.php: php artisan filament:assets')
        ->expectsOutputToContain('Pretend run: nothing was written.')
        ->assertSuccessful();

    expect($this->sandbox->hash())->toBe($before)
        ->and($this->runner->calls)->toBe([]);
});

it('creates no Modules directory under pretend', function (): void {
    File::deleteDirectory($this->sandbox->path('Modules'));
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore', '--pretend' => true])
        ->expectsOutputToContain('Would create Modules/ for the application\'s own modules.')
        ->expectsOutputToContain('Pretend run: nothing was written.')
        ->assertSuccessful();

    expect(is_dir($this->sandbox->path('Modules')))->toBeFalse()
        ->and($this->sandbox->hash())->toBe($before)
        ->and($this->runner->calls)->toBe([]);
});

it('names each default use of a laraplate connection the application does not declare', function (array $config, array $expected): void {
    $this->sandbox->write('config/database.php', "<?php\n\nreturn ['connections' => [], 'redis' => ['default' => []]];\n");
    $repository = new Repository(array_replace_recursive([
        'database' => ['default' => 'sqlite'],
        'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
        'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']]],
        'session' => ['driver' => 'file', 'connection' => null],
    ], $config));

    $notices = new DatabaseConnectionNotice($repository, $this->sandbox->path(), $this->core . '/config/database.php')->notices();

    // The Redis connections Laraplate's queue, cache and session keys name follow, unless a use above named them.
    $prescribed = [
        'cache' => 'Laraplate\'s cache.stores.redis.connection uses the Redis connection "cache", which Laraplate defines.',
        'queues' => 'Laraplate\'s queue.connections.redis.connection uses the Redis connection "queues", which Laraplate defines.',
        'sessions' => 'Laraplate\'s cache.stores.sessions.connection uses the Redis connection "sessions", which Laraplate defines.',
    ];

    foreach ($prescribed as $name => $use) {
        if (array_filter($expected, static fn (string $named): bool => str_contains($named, 'Redis connection "' . $name . '"')) === []) {
            $expected[] = $use;
        }
    }

    expect(array_column($notices, 'message'))->toBe(array_map(
        static fn (string $use): string => $use . ' The module activator reads it before Laraplate\'s configuration is merged: copy this entry into the "' . (str_contains($use, 'Redis') ? 'redis' : 'connections') . '" section of config/database.php.',
        $expected,
    ));

    foreach ($notices as $index => $notice) {
        preg_match('/connection "([^"]+)"/', $expected[$index], $name);

        expect($notice['snippet'][0])->toBe("        '" . $name[1] . "' => [");
    }
})->with([
    'the default database connection' => [
        ['database' => ['default' => 'oracle']],
        ['The default database connection uses the database connection "oracle", which Laraplate defines.'],
    ],
    'the default cache store' => [
        ['cache' => ['default' => 'redis', 'stores' => ['redis' => ['driver' => 'redis', 'connection' => 'cache']]]],
        ['The default cache store uses the Redis connection "cache", which Laraplate defines.'],
    ],
    'the default queue on redis' => [
        ['queue' => ['default' => 'redis', 'connections' => ['redis' => ['driver' => 'redis', 'connection' => 'queues']]]],
        ['The default queue uses the Redis connection "queues", which Laraplate defines.'],
    ],
    'the default queue on a database connection' => [
        ['queue' => ['default' => 'database', 'connections' => ['database' => ['driver' => 'database', 'connection' => 'db2']]]],
        ['The default queue uses the database connection "db2", which Laraplate defines.'],
    ],
    'the session' => [
        ['session' => ['driver' => 'redis', 'connection' => 'sessions']],
        ['The session uses the Redis connection "sessions", which Laraplate defines.'],
    ],
    'the session on the default database connection' => [
        ['database' => ['default' => 'db2_luw'], 'session' => ['driver' => 'database']],
        ['The default database connection uses the database connection "db2_luw", which Laraplate defines.'],
    ],
    'nothing on a laraplate connection' => [
        ['cache' => ['default' => 'redis', 'stores' => ['redis' => ['driver' => 'redis', 'connection' => 'default']]]],
        [],
    ],
]);

it('names on the first run every redis connection the printed queue, cache and session keys need', function (): void {
    // A stock Laravel 13 config/database.php declares the Redis connections default and cache only, and the running
    // queue and session do not use Laraplate's connections yet: the printed keys will.
    $this->sandbox->write('config/database.php', "<?php\n\nreturn ['connections' => [], 'redis' => ['default' => [], 'cache' => []]];\n");
    $repository = new Repository([
        'database' => ['default' => 'sqlite'],
        'cache' => ['default' => 'database', 'stores' => ['database' => ['driver' => 'database']]],
        'queue' => ['default' => 'database', 'connections' => ['database' => ['driver' => 'database'], 'redis' => ['driver' => 'redis', 'connection' => 'default']]],
        'session' => ['driver' => 'database', 'connection' => null],
    ]);

    $notices = new DatabaseConnectionNotice($repository, $this->sandbox->path(), $this->core . '/config/database.php')->notices();
    $core = (string) file_get_contents($this->core . '/config/database.php');

    expect(array_column($notices, 'message'))->toBe([
        'Laraplate\'s queue.connections.redis.connection uses the Redis connection "queues", which Laraplate defines. The module activator reads it before Laraplate\'s configuration is merged: copy this entry into the "redis" section of config/database.php.',
        'Laraplate\'s cache.stores.sessions.connection uses the Redis connection "sessions", which Laraplate defines. The module activator reads it before Laraplate\'s configuration is merged: copy this entry into the "redis" section of config/database.php.',
    ]);

    foreach (['queues' => 0, 'sessions' => 1] as $name => $index) {
        $snippet = $notices[$index]['snippet'];

        expect($snippet[0])->toBe("        '{$name}' => [")
            ->and(end($snippet))->toBe('        ],')
            ->and($core)->toContain(mb_trim($snippet[1]));
    }
});

it('prints the queues and sessions entries on the first install run', function (): void {
    $this->sandbox->write('config/database.php', "<?php\n\nreturn ['connections' => [], 'redis' => ['default' => [], 'cache' => []]];\n");

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('uses the Redis connection "queues", which Laraplate defines.')
        ->expectsOutputToContain('uses the Redis connection "sessions", which Laraplate defines.')
        ->expectsOutputToContain("        'queues' => [")
        ->expectsOutputToContain("        'sessions' => [");
});

it('shows each change in its own hunk with context lines', function (): void {
    $lines = array_map(strval(...), range(1, 20));
    $before = implode("\n", $lines) . "\n";
    $lines[1] = 'two';
    $lines[14] = 'fifteen';
    $after = implode("\n", $lines) . "\n";

    expect(InstallReport::diff('f', $before, $after))->toBe(implode("\n", [
        '--- a/f',
        '+++ b/f',
        '@@ -1,5 +1,5 @@',
        ' 1',
        '-2',
        '+two',
        ' 3',
        ' 4',
        ' 5',
        '@@ -12,7 +12,7 @@',
        ' 12',
        ' 13',
        ' 14',
        '-15',
        '+fifteen',
        ' 16',
        ' 17',
        ' 18',
    ]) . "\n");
});

it('shows a change of the trailing newline', function (): void {
    expect(InstallReport::diff('f', "a\nb", "a\nb\n"))->toBe("--- a/f\n+++ b/f\n@@ -1,2 +1,2 @@\n a\n-b\n\\ No newline at end of file\n+b\n")
        ->and(InstallReport::diff('f', "a\n", "a\n"))->toBe('');
});

it('keeps the content of a planned write with its diff', function (): void {
    $report = new InstallReport;

    $write = $report->planFile('config/app.php', "a\n", "b\n");

    expect($write->path)->toBe('config/app.php')
        ->and($write->content)->toBe("b\n")
        ->and($write->diff)->toBe($report->writes()['config/app.php']);
});

it('reads the items of a returned array by byte offset', function (): void {
    $source = new PhpArraySource("<?php\n\n// Configuração\nreturn [\n    'a' => 'café',\n    'b' => ['c' => Str::slug('é')],\n];\n");

    expect($source->itemText(['a']))->toBe("'a' => 'café'")
        ->and($source->itemText(['b', 'c']))->toBe("'c' => Str::slug('é')")
        ->and($source->itemText(['missing']))->toBeNull()
        ->and($source->endOfReturnedArray())->toBe([mb_strpos($source->code, "],\n];", 0, '8bit') + 2, false])
        ->and((new PhpArraySource("<?php\n\nreturn ['a' => 1]\n;"))->endOfReturnedArray())->toBe([mb_strlen("<?php\n\nreturn ['a' => 1", '8bit'), true])
        ->and((new PhpArraySource("<?php\n\n\$x = [];\nreturn \$x;\n"))->readable())->toBeFalse();
});

it('stops on an invalid statuses file and leaves it untouched', function (): void {
    $this->sandbox->write('modules_statuses.json', '{"Blog": true,');

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('modules_statuses.json is not valid JSON, so no module can be enabled.')
        ->assertExitCode(1);

    // Only the routes were listed, before the scan was enabled: nothing ran after the failure.
    expect(file_get_contents($this->sandbox->path('modules_statuses.json')))->toBe('{"Blog": true,')
        ->and(array_column($this->runner->calls, 'command'))->toBe([[PHP_BINARY, $this->sandbox->path('artisan'), 'route:list', '--json']]);
});

it('says on a real run that a module without module.json is not enabled', function (): void {
    unlink($this->sandbox->path('Modules/Cms/module.json'));

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('getlaraplate/laracms has no module.json on disk, so its module is not enabled in modules_statuses.json.')
        ->assertSuccessful();

    expect(json_decode((string) file_get_contents($this->sandbox->path('modules_statuses.json')), true))->toBe(['Core' => true]);
});

it('says on a real run that the scripts cannot be added to an invalid composer file', function (): void {
    $this->sandbox->write('composer.json', "not json\n");

    $this->artisan('laraplate:install', [...$this->continue, '--no-interaction' => true])
        ->expectsOutputToContain('composer.json is missing or is not a JSON object: add these scripts yourself')
        ->assertSuccessful();

    expect(file_get_contents($this->sandbox->path('composer.json')))->toBe("not json\n");
});

it('prints each instruction once on a real run and keeps the descriptions for pretend', function (): void {
    $this->sandbox->write('config/horizon.php', "<?php\n\nreturn ['path' => 'horizon'];\n");
    $output = new BufferedOutput();

    Artisan::call('laraplate:install', [...$this->continue, '--no-interaction' => true], $output);
    $printed = $output->fetch();

    expect(mb_substr_count($printed, 'config/horizon.php differs from Laraplate\'s template'))->toBe(1)
        ->and($printed)->not->toContain('Would run: php artisan config:clear');
});
