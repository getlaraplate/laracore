<?php

declare(strict_types=1);

use Laraplate\Core\Install\ApplicationConfigNotice;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\ProcessResult;
use Laraplate\Core\Tests\Stubs\Install\FakeModuleDependencies;
use Laraplate\Core\Tests\Stubs\Install\FakePlatformFacts;
use Laraplate\Core\Tests\Stubs\Install\FakeProcessRunner;
use Laraplate\Core\Tests\Support\InstallSandbox;

/*
 * The application's own configuration files win over the files Core merges, and queue.php, cache.php and session.php
 * are the application's alone. The install command prints the Laraplate keys they set otherwise, never a value of
 * the application.
 */

beforeEach(function (): void {
    $host = base_path();
    $this->sandbox = InstallSandbox::create();
    $this->core = dirname(__DIR__, 3);
    $this->notices = fn (): array => new ApplicationConfigNotice($this->sandbox->path(), $this->core)->notices();
    $this->noticeFor = function (string $file): ?array {
        foreach (($this->notices)() as $notice) {
            if (str_starts_with($notice['message'], 'config/' . $file . ' ')) {
                return $notice;
            }
        }

        return null;
    };

    // The host's own files carry every key Laraplate is tested with.
    foreach (['queue.php', 'cache.php', 'session.php'] as $file) {
        $this->sandbox->write('config/' . $file, (string) file_get_contents($host . '/config/' . $file));
    }
});

afterEach(function (): void {
    $this->sandbox->destroy();
});

it('lists the keys of a published Spatie permission config that replace Laraplate classes and tables, first', function (): void {
    $core = (string) file_get_contents($this->core . '/config/permission.php');
    $published = str_replace(
        ["env('ROLE_MODEL', Role::class)", 'CoreTables::Roles->value', "'teams' => false"],
        ['Spatie\Permission\Models\Role::class', "'roles'", "'teams' => true"],
        $core,
    );
    $this->sandbox->write('config/permission.php', $published);

    $notice = ($this->noticeFor)('permission.php');

    expect($notice)->not->toBeNull()
        ->and($notice['message'])->toContain('config/permission.php is the application\'s and wins over Laraplate\'s for every key it sets')
        ->and($notice['message'])->toContain('models.role, table_names.roles, teams')
        ->and($notice['message'])->toContain('Laraplate\'s file is ' . $this->core . '/config/permission.php.')
        ->and($notice['snippet'])->toBe([
            "    models.role => env('ROLE_MODEL', \\Laraplate\\Core\\Models\\Role::class)",
            "    table_names.roles => 'vend_roles'",
            '    teams => false',
        ]);
});

it('leaves out the keys the application lacks or sets to Laraplate\'s value', function (): void {
    $this->sandbox->write('config/auth.php', <<<'PHP'
        <?php

        return [
            'defaults' => ['guard' => 'web'],
            'providers' => [
                'users' => ['driver' => 'eloquent', 'model' => env('AUTH_MODEL', App\Models\User::class)],
            ],
        ];
        PHP);

    expect(($this->noticeFor)('auth.php'))->toBeNull();
});

it('never prints a value of the application', function (): void {
    $this->sandbox->write('config/services.php', "<?php\n\nreturn ['google' => ['client_id' => 'acme-client', 'client_secret' => 'super-secret-value', 'redirect' => env('SOCIALITE_REDIRECT')]];\n");

    $notice = ($this->noticeFor)('services.php');

    expect($notice['message'])->toContain('google.client_id, google.client_secret')
        ->and(json_encode(($this->notices)(), JSON_THROW_ON_ERROR))->not->toContain('super-secret-value')->not->toContain('acme-client')
        ->and($notice['snippet'])->toContain("    google.client_secret => env('GOOGLE_CLIENT_SECRET')");
});

it('prints nothing for the queue, cache and session files of the development host', function (): void {
    expect(($this->noticeFor)('queue.php'))->toBeNull()
        ->and(($this->noticeFor)('session.php'))->toBeNull()
        ->and(array_filter(($this->notices)(), static fn (array $notice): bool => str_starts_with($notice['message'], 'config/cache.php stays')))->toBe([]);
});

it('lists the Laraplate keys of the stock queue, cache and session configuration', function (): void {
    foreach (['queue.php', 'cache.php', 'session.php'] as $file) {
        unlink($this->sandbox->path('config/' . $file));
    }

    $queue = ($this->noticeFor)('queue.php');
    $session = ($this->noticeFor)('session.php');

    expect($queue['message'])->toContain('config/queue.php stays the application\'s')
        ->and($queue['message'])->toContain('connections.database.after_commit, connections.beanstalkd.after_commit, connections.sqs.after_commit, connections.redis.connection')
        ->and($queue['message'])->toContain($this->core . '/resources/install/config/keys/queue.php')
        ->and($queue['snippet'])->toContain("    connections.redis.connection => env('REDIS_QUEUE_CONNECTION', 'queues')")
        ->and($session['message'])->toContain('config/session.php stays the application\'s')
        ->and(($this->noticeFor)('cache.php')['snippet'])->toContain("    stores.sessions.driver => 'redis'");
});

it('asks for serializable_classes null in place of the false of the Laravel 13 skeleton, and accepts the key missing', function (): void {
    $host = (string) file_get_contents(base_path('config/cache.php'));
    $this->sandbox->write('config/cache.php', preg_replace('/^return \[$/m', "return [\n    'serializable_classes' => false,", $host, 1));
    $notice = ($this->noticeFor)('cache.php');

    expect($host)->not->toContain('serializable_classes')
        ->and($notice['message'])->toContain('otherwise or not at all: serializable_classes.')
        ->and($notice['snippet'])->toBe(['    serializable_classes => null']);
});

it('compares an application file with the entries Laravel merges in from its defaults', function (): void {
    $this->sandbox->write('config/queue.php', "<?php\n\nreturn ['default' => 'redis', 'connections' => ['sync' => ['driver' => 'sync']]];\n");

    // The Redis entry comes from Laravel's defaults, whose after_commit is false.
    expect(($this->noticeFor)('queue.php')['message'])->toContain('connections.redis.after_commit');
});

it('prints the notices in the install run', function (): void {
    $this->sandbox->write('app/Models/User.php', InstallSandbox::userModel('AlreadyCore'));
    $this->sandbox->write('bootstrap/app.php', "<?php\n\n\$middleware->throttleWithRedis();\n\$middleware->web(append: ['auth.session']);\n");
    $this->sandbox->write('config/services.php', "<?php\n\nreturn ['google' => ['client_secret' => 'super-secret-value']];\n");
    $this->app->instance(PlatformFacts::class, new FakePlatformFacts(installedPackages: ['getlaraplate/laracore']));
    $this->app->instance(ProcessRunner::class, new FakeProcessRunner(answers: ['route:list' => new ProcessResult(0, '[]')]));
    $this->app->instance(ModuleDependencies::class, new FakeModuleDependencies());

    $this->artisan('laraplate:install', ['--continue' => true, '--modules' => 'getlaraplate/laracore', '--no-interaction' => true])
        ->expectsOutputToContain('config/services.php is the application\'s and wins over Laraplate\'s for every key it sets')
        ->doesntExpectOutputToContain('super-secret-value')
        ->assertSuccessful();
});
