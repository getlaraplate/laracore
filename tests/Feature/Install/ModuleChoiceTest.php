<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Laraplate\Core\Install\ComposerModuleDependencies;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\LocalPackages;
use Laraplate\Core\Install\ModuleCatalog;
use Laraplate\Core\Install\ProcessResult;
use Laraplate\Core\Install\SymfonyProcessRunner;
use Laraplate\Core\Tests\Stubs\Install\FakeModuleDependencies;
use Laraplate\Core\Tests\Stubs\Install\FakePlatformFacts;
use Laraplate\Core\Tests\Stubs\Install\FakeProcessRunner;
use Laraplate\Core\Tests\Support\InstallSandbox;

beforeEach(function (): void {
    $this->sandbox = InstallSandbox::create();
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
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
    $this->facts = new FakePlatformFacts();
    $this->runner = new FakeProcessRunner(answers: ['route:list' => new ProcessResult(0, '[]')]);
    $this->app->instance(PlatformFacts::class, $this->facts);
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new FakeModuleDependencies());
});

afterEach(function (): void {
    $this->sandbox->destroy();
});

$allModuleOptions = [
    'getlaraplate/laraai' => 'ai: Embeddings, vector search, automatic translation, moderation and an in-app assistant',
    'getlaraplate/laracms' => 'cms: Contents, categories, tags, moderated comments and multilingual publishing',
    'getlaraplate/laracrm' => 'crm: Counterparties, contacts, leads and opportunities',
    'getlaraplate/laraerp' => 'erp: Multi-company accounting, sales, purchases, invoicing, inventory and projects',
    'getlaraplate/larames' => 'mes: Work orders, routings, shop-floor events, traceability, quality and KPIs',
    'getlaraplate/larasao' => 'sao: Ticketing that correlates code, errors and work',
    'getlaraplate/larashop' => 'shop: Online sales channel built on CMS content, ERP items and SAO support',
];

it('forces core and offers the suggested modules', function () use ($allModuleOptions): void {
    $this->artisan('laraplate:install')
        ->expectsChoice('Which modules do you want to install? Core is always installed.', ['getlaraplate/laracms'], $allModuleOptions, strict: true)
        ->expectsConfirmation('Run this command now?', 'no')
        ->expectsOutputToContain('composer require getlaraplate/laracore getlaraplate/laracms')
        ->assertSuccessful();

    expect($this->runner->calls)->toBe([]);
});

it('adds required modules and says why', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore'];

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--no-interaction' => true])
        ->expectsOutputToContain('Adding getlaraplate/laraerp: required by getlaraplate/larames.')
        ->expectsOutputToContain('Adding getlaraplate/laracrm: required by getlaraplate/larames through getlaraplate/laraerp.')
        ->doesntExpectOutputToContain('Adding getlaraplate/laracore')
        ->assertSuccessful();

    expect($this->runner->calls[0]['command'])->toBe(['composer', 'require', 'getlaraplate/larames', 'getlaraplate/laraerp', 'getlaraplate/laracrm']);
});

it('names every chosen module that pulls a package in', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore'];

    $this->artisan('laraplate:install', ['--modules' => 'mes,shop', '--no-interaction' => true])
        ->expectsOutputToContain('Adding getlaraplate/laraerp: required by getlaraplate/larames, getlaraplate/larashop.')
        ->expectsOutputToContain('Adding getlaraplate/laracms: required by getlaraplate/larashop.')
        ->expectsOutputToContain('Adding getlaraplate/laracrm: required by getlaraplate/larames through getlaraplate/laraerp, getlaraplate/larashop through getlaraplate/laraerp.')
        ->assertSuccessful();
});

it('leaves a chain through another chosen module to that module', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore'];
    $this->app->instance(ModuleDependencies::class, new FakeModuleDependencies([
        'getlaraplate/larames' => ['getlaraplate/laraerp', 'getlaraplate/larashop'],
        'getlaraplate/laraerp' => ['getlaraplate/laracrm'],
        'getlaraplate/larashop' => ['getlaraplate/laracrm'],
    ]));

    $this->artisan('laraplate:install', ['--modules' => 'mes,erp', '--no-interaction' => true])
        ->expectsOutputToContain('Adding getlaraplate/larashop: required by getlaraplate/larames.')
        ->expectsOutputToContain('Adding getlaraplate/laracrm: required by getlaraplate/larames through getlaraplate/larashop, getlaraplate/laraerp.')
        ->doesntExpectOutputToContain('through getlaraplate/laraerp')
        ->assertSuccessful();

    expect($this->runner->calls[0]['command'])->toBe(['composer', 'require', 'getlaraplate/larames', 'getlaraplate/laraerp', 'getlaraplate/larashop', 'getlaraplate/laracrm']);
});

it('names every module of a longer chain', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore'];
    $this->app->instance(ModuleDependencies::class, new FakeModuleDependencies([
        'getlaraplate/larashop' => ['getlaraplate/larames'],
        'getlaraplate/larames' => ['getlaraplate/laraerp'],
        'getlaraplate/laraerp' => ['getlaraplate/laracrm'],
    ]));

    $this->artisan('laraplate:install', ['--modules' => 'shop', '--no-interaction' => true])
        ->expectsOutputToContain('Adding getlaraplate/larames: required by getlaraplate/larashop.')
        ->expectsOutputToContain('Adding getlaraplate/laraerp: required by getlaraplate/larashop through getlaraplate/larames.')
        ->expectsOutputToContain('Adding getlaraplate/laracrm: required by getlaraplate/larashop through getlaraplate/larames through getlaraplate/laraerp.')
        ->assertSuccessful();
});

it('refuses a required getlaraplate package that is not a module of the catalog before composer runs', function (): void {
    $before = $this->sandbox->hash();
    $dependencies = new FakeModuleDependencies([
        'getlaraplate/larames' => ['getlaraplate/laraerp'],
        'getlaraplate/laraerp' => ['getlaraplate/laracore', 'getlaraplate/brand'],
    ]);
    $this->app->instance(ModuleDependencies::class, $dependencies);

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--no-interaction' => true])
        ->expectsOutputToContain('getlaraplate/laraerp requires getlaraplate/brand, which is not a module this version of getlaraplate/laracore offers')
        ->expectsOutputToContain('Nothing was installed.')
        ->assertExitCode(1);

    expect($this->runner->calls)->toBe([])
        ->and($dependencies->asked)->not->toContain('getlaraplate/brand')
        ->and($this->sandbox->hash())->toBe($before);
});

it('takes short and full names without interaction', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore'];

    $this->artisan('laraplate:install', ['--modules' => 'CMS, getlaraplate/laraerp', '--no-interaction' => true])->assertSuccessful();

    expect($this->runner->calls[0]['command'])->toBe(['composer', 'require', 'getlaraplate/laracms', 'getlaraplate/laraerp', 'getlaraplate/laracrm']);
});

it('installs core only without the flag when not interactive', function (): void {
    $this->artisan('laraplate:install', ['--no-interaction' => true])->assertSuccessful();

    expect(implode(' ', $this->runner->calls[0]['command']))->toBe('composer require getlaraplate/laracore');
});

it('rejects an unknown module name with a failure', function (): void {
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', ['--modules' => 'cms,nope', '--no-interaction' => true])
        ->expectsOutputToContain('Unknown module "nope"')
        ->assertExitCode(1);

    expect($this->runner->calls)->toBe([])
        ->and($this->sandbox->hash())->toBe($before);
});

it('prints the composer command and asks before running it, then continues in a fresh process', function (): void {
    $this->artisan('laraplate:install', ['--modules' => 'cms', '--migrate' => true, '--patch-user' => true])
        ->expectsOutputToContain('composer require getlaraplate/laracore getlaraplate/laracms')
        ->expectsConfirmation('Run this command now?', 'yes')
        ->assertSuccessful();

    expect($this->runner->calls)->toHaveCount(2)
        ->and($this->runner->calls[0])->toBe(['command' => ['composer', 'require', 'getlaraplate/laracore', 'getlaraplate/laracms'], 'cwd' => $this->sandbox->path()])
        ->and($this->runner->calls[1])->toBe(['command' => [
            PHP_BINARY,
            $this->sandbox->path('artisan'),
            'laraplate:install',
            '--continue',
            '--modules=getlaraplate/laracore,getlaraplate/laracms',
            '--migrate',
            '--patch-user',
        ], 'cwd' => $this->sandbox->path()]);
});

it('runs nothing and stops when the composer command is declined', function (): void {
    $this->artisan('laraplate:install', ['--modules' => 'cms'])
        ->expectsConfirmation('Run this command now?', 'no')
        ->expectsOutputToContain('Nothing was installed')
        ->assertSuccessful();

    expect($this->runner->calls)->toBe([]);
});

it('forwards no-interaction to the fresh process and streams the child output', function (): void {
    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true])->assertSuccessful();

    expect($this->runner->streaming)->toBe([true, true])
        ->and($this->runner->calls[1]['command'])->toContain('--no-interaction');
});

it('gives the fresh process the terminal when interactive and a tty is supported', function (): void {
    $this->artisan('laraplate:install', ['--modules' => 'cms'])
        ->expectsConfirmation('Run this command now?', 'yes')
        ->doesntExpectOutputToContain('non-interactively')
        ->assertSuccessful();

    expect($this->runner->ttys)->toBe([false, true])
        ->and($this->runner->calls[1]['command'])->not->toContain('--no-interaction');
});

it('forwards no-interaction without a terminal when not interactive', function (): void {
    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true])->assertSuccessful();

    expect($this->runner->ttys)->toBe([false, false])
        ->and($this->runner->calls[1]['command'])->toContain('--no-interaction');
});

it('forwards no-interaction and says so when interactive without tty support', function (): void {
    $this->facts->tty = false;

    $this->artisan('laraplate:install', ['--modules' => 'cms'])
        ->expectsConfirmation('Run this command now?', 'yes')
        ->expectsOutputToContain('the remaining steps run non-interactively and will print what they would change instead of asking')
        ->assertSuccessful();

    expect($this->runner->ttys)->toBe([false, false])
        ->and($this->runner->calls[1]['command'])->toContain('--no-interaction');
});

it('reads tty support from the platform and passes it to a real child', function (): void {
    expect(app(Laraplate\Core\Install\RuntimePlatformFacts::class)->ttySupported())->toBe(Symfony\Component\Process\Process::isTtySupported());

    $result = (new SymfonyProcessRunner())->run([PHP_BINARY, '-r', 'echo "ok";'], sys_get_temp_dir(), null, false);

    expect($result->output)->toBe('ok');
});

it('fails with the composer output when composer require fails', function (): void {
    $this->runner = new FakeProcessRunner([new ProcessResult(2, '', 'Your requirements could not be resolved')]);
    $this->app->instance(ProcessRunner::class, $this->runner);

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true])
        ->expectsOutputToContain('composer require failed with exit code 2')
        ->expectsOutputToContain('Your requirements could not be resolved')
        ->assertExitCode(1);

    expect($this->runner->calls)->toHaveCount(1);
});

it('prints the streamed error output of a failed composer require once', function (): void {
    $this->runner = new FakeProcessRunner([new ProcessResult(2, '', 'Your requirements could not be resolved')]);
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->withoutMockingConsoleOutput();

    $exitCode = $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(1)
        ->and(mb_substr_count($output, 'Your requirements could not be resolved'))->toBe(1)
        ->and($output)->toContain('composer require failed with exit code 2');
});

it('fails cleanly when the module catalogue cannot be read', function (): void {
    $file = $this->sandbox->path('core.json');
    file_put_contents($file, '{"suggest":');
    $this->app->instance(ModuleCatalog::class, new ModuleCatalog($file));

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true])
        ->expectsOutputToContain('Syntax error')
        ->assertExitCode(1);

    expect($this->runner->calls)->toBe([]);
});

it('fails cleanly when a step cannot write to the application', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore', 'getlaraplate/laracms'];
    // A file where the step creates the Modules directory: mkdir() warns, and Laravel raises the warning.
    $this->sandbox->write('Modules', '');

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true])
        ->expectsOutputToContain('mkdir(): File exists')
        ->doesntExpectOutputToContain('Raised at')
        ->assertExitCode(1);
});

it('names where a stopping warning was raised when the run is verbose', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore', 'getlaraplate/laracms'];
    $this->sandbox->write('Modules', '');

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true, '--verbose' => true])
        ->expectsOutputToContain('mkdir(): File exists')
        ->expectsOutputToContain('Raised at ')
        ->expectsOutputToContain('(ErrorException)')
        ->assertExitCode(1);
});

it('returns the exit code of the fresh process', function (): void {
    $this->runner = new FakeProcessRunner([new ProcessResult(0), new ProcessResult(4)]);
    $this->app->instance(ProcessRunner::class, $this->runner);

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true])->assertExitCode(4);
});

it('skips composer for packages already installed and continues in the same process', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore', 'getlaraplate/laracms'];

    $this->artisan('laraplate:install', ['--modules' => 'cms', '--no-interaction' => true])
        ->expectsOutputToContain('Every chosen package is already installed')
        ->assertSuccessful();

    expect(array_column($this->runner->calls, 'command'))->toBe($this->childCommands);
});

it('requires only the packages that are missing', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore', 'getlaraplate/laraerp'];

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--no-interaction' => true])->assertSuccessful();

    expect($this->runner->calls[0]['command'])->toBe(['composer', 'require', 'getlaraplate/larames', 'getlaraplate/laracrm']);
});

it('runs nothing under pretend and does not ask', function (): void {
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--pretend' => true])
        ->expectsOutputToContain('composer require getlaraplate/laracore getlaraplate/larames getlaraplate/laraerp getlaraplate/laracrm')
        ->expectsOutputToContain('Pretend run: nothing was written.')
        ->assertSuccessful();

    expect($this->runner->calls)->toBe([])
        ->and($this->sandbox->hash())->toBe($before);
});

it('only reads requirements from composer under pretend', function (): void {
    $show = static fn (string $requires): ProcessResult => new ProcessResult(0, '{"requires":' . $requires . '}');
    $this->runner = new FakeProcessRunner([$show('{"getlaraplate/laraerp":"^1.0"}'), $show('{"getlaraplate/laracore":"^1.0","getlaraplate/laracrm":"^1.0"}'), $show('{"getlaraplate/laracore":"^1.0"}')]);
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new ComposerModuleDependencies($this->runner, $this->app, new LocalPackages($this->app)));

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--pretend' => true])->assertSuccessful();

    expect(array_column($this->runner->calls, 'command'))->toBe([
        ['composer', 'show', '--all', '--format=json', 'getlaraplate/larames'],
        ['composer', 'show', '--all', '--format=json', 'getlaraplate/laraerp'],
        ['composer', 'show', '--all', '--format=json', 'getlaraplate/laracrm'],
    ]);
});

it('resumes under --continue without choosing modules or running composer', function (): void {
    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/laracms', '--no-interaction' => true])->assertSuccessful();

    expect(array_column($this->runner->calls, 'command'))->toBe($this->childCommands);
});

it('lists only the module packages of core suggest', function (): void {
    $catalog = new ModuleCatalog();

    expect(array_keys($catalog->optional()))->toBe([
        'getlaraplate/laraai',
        'getlaraplate/laracms',
        'getlaraplate/laracrm',
        'getlaraplate/laraerp',
        'getlaraplate/larames',
        'getlaraplate/larasao',
        'getlaraplate/larashop',
    ])->and($catalog->optional()['getlaraplate/laracrm'])->toBe('Counterparties, contacts, leads and opportunities');
});

it('resolves short and full names case-insensitively', function (string $input, string $package): void {
    expect((new ModuleCatalog())->resolve($input))->toBe($package);
})->with([
    'short' => ['cms', 'getlaraplate/laracms'],
    'short upper' => ['MES', 'getlaraplate/larames'],
    'full' => ['getlaraplate/laraerp', 'getlaraplate/laraerp'],
    'full mixed' => ['GetLaraplate/LaraShop', 'getlaraplate/larashop'],
    'core' => ['core', 'getlaraplate/laracore'],
]);

it('throws on an unknown module name', function (string $input): void {
    expect(fn (): string => (new ModuleCatalog())->resolve($input))->toThrow(InvalidArgumentException::class, 'Unknown module');
})->with(['nope', 'yajra/laravel-oci8', 'oci8', '']);

it('reads the module catalogue from a given composer file', function (): void {
    $file = $this->sandbox->path('core.json');
    file_put_contents($file, '{"suggest":{"getlaraplate/laraxyz":"Xyz things","vendor/driver":"A driver"}}');

    expect((new ModuleCatalog($file))->optional())->toBe(['getlaraplate/laraxyz' => 'Xyz things']);
});

it('reads the direct getlaraplate requirements from composer show', function (): void {
    $runner = new FakeProcessRunner([new ProcessResult(0, '{"requires":{"php":"^8.5","getlaraplate/laraerp":"^1.0","laravel/framework":"^13"}}')]);

    $requires = (new ComposerModuleDependencies($runner, $this->app, new LocalPackages($this->app)))->requires('getlaraplate/larames');

    expect($requires)->toBe(['getlaraplate/laraerp'])
        ->and($runner->calls[0])->toBe(['command' => ['composer', 'show', '--all', '--format=json', 'getlaraplate/larames'], 'cwd' => $this->sandbox->path()]);
});

it('reads a checked-out module from Modules without any process, as on the development host', function (): void {
    $this->sandbox->write('Modules/Mes/composer.json', '{"name":"getlaraplate/larames","require":{"php":"^8.5","getlaraplate/laraerp":"^1.0"}}');
    $runner = new FakeProcessRunner();

    $requires = (new ComposerModuleDependencies($runner, $this->app, new LocalPackages($this->app)))->requires('getlaraplate/larames');

    expect($requires)->toBe(['getlaraplate/laraerp'])
        ->and($runner->calls)->toBe([]);
});

it('reads an installed package from its install path without any process', function (): void {
    $runner = new FakeProcessRunner();
    $json = (new LocalPackages($this->app))->composerJson('laravel/prompts');

    $requires = (new ComposerModuleDependencies($runner, $this->app, new LocalPackages($this->app)))->requires('laravel/prompts');

    expect($json['require'])->toHaveKey('php')
        ->and($requires)->toBe([])
        ->and($runner->calls)->toBe([])
        ->and((new LocalPackages($this->app))->composerJson('getlaraplate/not-here'))->toBeNull();
});

it('does not take a module checkout for another package', function (): void {
    $this->sandbox->write('Modules/Mes/composer.json', '{"name":"getlaraplate/larames"}');

    expect((new LocalPackages($this->app))->composerJson('getlaraplate/laraerp'))->toBeNull();
});

it('counts a checked-out module as installed', function (): void {
    $this->sandbox->write('Modules/Mes/composer.json', '{"name":"getlaraplate/larames"}');
    $facts = new Laraplate\Core\Install\RuntimePlatformFacts($this->app, new LocalPackages($this->app));

    expect($facts->isInstalled('getlaraplate/larames'))->toBeTrue()
        ->and($facts->isInstalled('getlaraplate/laraerp'))->toBeFalse();
});

it('chooses a checked-out module on the host with no composer call at all', function (): void {
    foreach (['Mes' => ['larames', ['getlaraplate/laraerp']], 'Erp' => ['laraerp', ['getlaraplate/laracore', 'getlaraplate/laracrm']], 'Crm' => ['laracrm', ['getlaraplate/laracore']], 'Core' => ['laracore', []]] as $dir => [$name, $requires]) {
        $this->sandbox->write("Modules/{$dir}/composer.json", json_encode(['name' => 'getlaraplate/' . $name, 'require' => array_fill_keys($requires, '^1.0')], JSON_THROW_ON_ERROR));
    }

    $this->app->instance(PlatformFacts::class, new Laraplate\Core\Install\RuntimePlatformFacts($this->app, new LocalPackages($this->app)));
    $this->app->instance(ModuleDependencies::class, new ComposerModuleDependencies($this->runner, $this->app, new LocalPackages($this->app)));

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--no-interaction' => true])
        ->expectsOutputToContain('Adding getlaraplate/laraerp: required by getlaraplate/larames.')
        ->assertSuccessful();

    expect(array_column($this->runner->calls, 'command'))->toBe($this->childCommands);
});

it('treats a package with no requires as having none', function (string $json): void {
    $runner = new FakeProcessRunner([new ProcessResult(0, $json)]);

    expect((new ComposerModuleDependencies($runner, $this->app, new LocalPackages($this->app)))->requires('getlaraplate/laraai'))->toBe([]);
})->with(['empty object' => '{"requires":{}}', 'missing key' => '{"name":"x"}']);

it('explains a failed or unreadable composer show', function (ProcessResult $result, string $message): void {
    $dependencies = new ComposerModuleDependencies(new FakeProcessRunner([$result]), $this->app, new LocalPackages($this->app));

    expect(fn (): array => $dependencies->requires('getlaraplate/larames'))->toThrow(RuntimeException::class, $message);
})->with([
    'failed' => [new ProcessResult(1, '', 'Package "getlaraplate/larames" not found'), 'Composer could not describe getlaraplate/larames (exit code 1): Package "getlaraplate/larames" not found'],
    'not json' => [new ProcessResult(0, 'oops'), 'Composer returned something other than JSON for getlaraplate/larames'],
]);

it('reports a composer failure while resolving as a command failure', function (): void {
    $this->runner = new FakeProcessRunner([new ProcessResult(1, '', 'no network')]);
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new ComposerModuleDependencies($this->runner, $this->app, new LocalPackages($this->app)));

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--no-interaction' => true])
        ->expectsOutputToContain('Composer could not describe getlaraplate/larames')
        ->assertExitCode(1);
});

it('names the repositories to add when Composer cannot find a chosen module', function (): void {
    // What Composer 2.11.4 prints on stderr, exit code 1, for a package no repository of the application offers.
    $notFound = new ProcessResult(1, '', "Composer could not detect the root package (acme/shop) version, defaulting to '1.0.0'. See https://getcomposer.org/root-version\n\nIn ShowCommand.php line 333:\n\n  Package \"getlaraplate/larames\" not found.\n");
    $this->sandbox->write('Modules/Core/composer.json', '{"name":"getlaraplate/laracore"}');
    $this->runner = new FakeProcessRunner([$notFound]);
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new ComposerModuleDependencies($this->runner, $this->app, new LocalPackages($this->app)));

    $command = $this->artisan('laraplate:install', ['--modules' => 'mes', '--no-interaction' => true])
        ->expectsOutputToContain('Composer cannot find getlaraplate/larames')
        ->doesntExpectOutputToContain('composer config repositories.laracore ');

    foreach (['ai', 'cms', 'crm', 'erp', 'mes', 'sao', 'shop'] as $short) {
        $command->expectsOutputToContain(sprintf('composer config repositories.lara%1$s \'{"type":"vcs","url":"https://github.com/getlaraplate/lara%1$s","no-api":true}\'', $short));
    }

    $command->assertExitCode(1)->run();

    expect(array_column($this->runner->calls, 'command'))->toBe([['composer', 'show', '--all', '--format=json', 'getlaraplate/larames']])
        ->and($this->runner->commandsWith('require'))->toBe([]);
});

it('keeps Composer\'s own error when show fails for another reason', function (ProcessResult $result): void {
    $this->runner = new FakeProcessRunner([$result]);
    $this->app->instance(ProcessRunner::class, $this->runner);
    $this->app->instance(ModuleDependencies::class, new ComposerModuleDependencies($this->runner, $this->app, new LocalPackages($this->app)));

    $this->artisan('laraplate:install', ['--modules' => 'mes', '--no-interaction' => true])
        ->expectsOutputToContain('Composer could not describe getlaraplate/larames')
        ->doesntExpectOutputToContain('composer config repositories.')
        ->assertExitCode(1);
})->with([
    'a download failure' => [new ProcessResult(1, '', 'Failed to download getlaraplate/larames from dist: curl error 6')],
    // What Composer 2.11.4 prints offline: the same "not found", after saying Packagist could not be loaded.
    'no network' => [new ProcessResult(1, '', "https://repo.packagist.org could not be fully loaded (Network disabled, request canceled: https://repo.packagist.org/p2/getlaraplate/larames.json), package information was loaded from the local cache and may be out of date\n\nIn ShowCommand.php line 333:\n\n  Package \"getlaraplate/larames\" not found.\n")],
]);

it('streams the output of a real child process to the callback', function (): void {
    $chunks = [];

    $result = (new SymfonyProcessRunner())->run([PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err");'], sys_get_temp_dir(), function (string $chunk) use (&$chunks): void {
        $chunks[] = $chunk;
    });

    expect(implode('', $chunks))->toContain('out')->toContain('err')
        ->and($result->output)->toBe('out');
});

it('sets the given environment on a real child process, on top of the inherited one', function (): void {
    putenv('LARAPLATE_INHERITED_PROBE=inherited');

    try {
        $result = (new SymfonyProcessRunner())->run(
            [PHP_BINARY, '-r', 'echo getenv("LARAPLATE_INHERITED_PROBE"), "|", getenv("APP_ROUTES_CACHE");'],
            sys_get_temp_dir(),
            environment: ['APP_ROUTES_CACHE' => 'bootstrap/cache/none.php'],
        );
    } finally {
        putenv('LARAPLATE_INHERITED_PROBE');
    }

    expect($result->output)->toBe('inherited|bootstrap/cache/none.php');
});

it('lets the fake runner replay its output to the callback', function (): void {
    $seen = '';

    (new FakeProcessRunner([new ProcessResult(0, 'hello')]))->run(['x'], '/', function (string $chunk) use (&$seen): void {
        $seen .= $chunk;
    });

    expect($seen)->toBe('hello');
});

it('lets the fake runner replay its error output to the callback after its output, as the real runner streams both', function (): void {
    $chunks = [];

    (new FakeProcessRunner([new ProcessResult(1, 'out', 'err')]))->run(['x'], '/', function (string $chunk) use (&$chunks): void {
        $chunks[] = $chunk;
    });

    expect($chunks)->toBe(['out', 'err']);
});

it('reads the catalogue file once', function (): void {
    $file = $this->sandbox->path('core.json');
    file_put_contents($file, '{"suggest":{"getlaraplate/laraxyz":"Xyz things"}}');
    $catalog = new ModuleCatalog($file);

    expect($catalog->resolve('xyz'))->toBe('getlaraplate/laraxyz');

    unlink($file);

    expect($catalog->resolve('getlaraplate/laraxyz'))->toBe('getlaraplate/laraxyz')
        ->and($catalog->optional())->toBe(['getlaraplate/laraxyz' => 'Xyz things']);
});
