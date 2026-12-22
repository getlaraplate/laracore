<?php

declare(strict_types=1);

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
    // the module scan is enabled, and no migration is pending.
    $this->childCommands = [
        [PHP_BINARY, $this->sandbox->path('artisan'), 'route:list', '--json'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'config:clear'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'route:list', '--json'],
        [PHP_BINARY, $this->sandbox->path('artisan'), 'migrate:status', '--pending', '--no-ansi'],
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
        ->expectsOutputToContain('Adding getlaraplate/laracrm: required by getlaraplate/larames.')
        ->doesntExpectOutputToContain('Adding getlaraplate/laracore')
        ->assertSuccessful();

    expect($this->runner->calls[0]['command'])->toBe(['composer', 'require', 'getlaraplate/larames', 'getlaraplate/laraerp', 'getlaraplate/laracrm']);
});

it('names every chosen module that pulls a package in', function (): void {
    $this->facts->installedPackages = ['getlaraplate/laracore'];

    $this->artisan('laraplate:install', ['--modules' => 'mes,shop', '--no-interaction' => true])
        ->expectsOutputToContain('Adding getlaraplate/laraerp: required by getlaraplate/larames, getlaraplate/larashop.')
        ->expectsOutputToContain('Adding getlaraplate/laracms: required by getlaraplate/larashop.')
        ->assertSuccessful();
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
    $json = (new LocalPackages($this->app))->composerJson('laravel/prompts');

    expect($json['require'])->toHaveKey('php')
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

it('streams the output of a real child process to the callback', function (): void {
    $chunks = [];

    $result = (new SymfonyProcessRunner())->run([PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err");'], sys_get_temp_dir(), function (string $chunk) use (&$chunks): void {
        $chunks[] = $chunk;
    });

    expect(implode('', $chunks))->toContain('out')->toContain('err')
        ->and($result->output)->toBe('out');
});

it('lets the fake runner replay its output to the callback', function (): void {
    $seen = '';

    (new FakeProcessRunner([new ProcessResult(0, 'hello')]))->run(['x'], '/', function (string $chunk) use (&$seen): void {
        $seen .= $chunk;
    });

    expect($seen)->toBe('hello');
});
