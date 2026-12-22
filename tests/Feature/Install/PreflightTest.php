<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallPreflight;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\ProcessResult;
use Laraplate\Core\Install\RuntimePlatformFacts;
use Laraplate\Core\Install\SymfonyProcessRunner;
use Laraplate\Core\Tests\Stubs\Install\FakePlatformFacts;
use Laraplate\Core\Tests\Stubs\Install\FakeProcessRunner;
use Laraplate\Core\Tests\Support\InstallSandbox;

beforeEach(function (): void {
    $this->sandbox = null;
    $this->facts = new FakePlatformFacts(installedPackages: ['getlaraplate/laracore']);
    $this->app->instance(PlatformFacts::class, $this->facts);
    $this->app->instance(ProcessRunner::class, new FakeProcessRunner());
});

afterEach(function (): void {
    $this->sandbox?->destroy();
});

/**
 * Run the command against the sandbox and assert it refused with the reason, writing nothing.
 */
$expectRefusal = function (object $test, string $reason): void {
    $before = $test->sandbox->hash();

    $test->artisan('laraplate:install')->expectsOutputToContain($reason)->assertExitCode(1);

    expect($test->sandbox->hash())->toBe($before);
};

/**
 * Replace the users table with one whose key is built by the callback.
 */
$replaceUsersTable = function (Closure $key): void {
    Schema::disableForeignKeyConstraints();
    Schema::dropIfExists('users');
    Schema::create('users', function (Blueprint $table) use ($key): void {
        $key($table);
        $table->string('name');
    });
    Schema::enableForeignKeyConstraints();
};

it('stops on PHP older than 8.5', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create();
    $this->facts->php = '8.4.9';

    $expectRefusal($this, 'PHP 8.5.0 or newer is required, this is PHP 8.4.9.');
});

it('stops on another Laravel major', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create();
    $this->facts->laravel = '12.40.0';

    $expectRefusal($this, 'Laravel ^13 is required, this is Laravel 12.40.0.');
});

it('stops on a missing extension', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create();
    $this->facts->extensions = ['pcntl', 'posix', 'sockets', 'intl'];

    $expectRefusal($this, 'The PHP extension "redis" is required and is not loaded.');
});

it('stops when Breeze is installed', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create();
    $this->facts->installedPackages = ['laravel/breeze'];

    $expectRefusal($this, 'laravel/breeze is installed.');
});

it('stops when Jetstream is installed', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create();
    $this->facts->installedPackages = ['laravel/jetstream'];

    $expectRefusal($this, 'laravel/jetstream is installed.');
});

it('stops on UUID user keys', function () use ($expectRefusal, $replaceUsersTable): void {
    $this->sandbox = InstallSandbox::create();
    $replaceUsersTable(fn (Blueprint $table): mixed => $table->uuid('id')->primary());

    $expectRefusal($this, 'UUID and ULID keys are not supported.');
});

it('stops on ULID user keys', function () use ($expectRefusal, $replaceUsersTable): void {
    $this->sandbox = InstallSandbox::create();
    $replaceUsersTable(fn (Blueprint $table): mixed => $table->ulid('id')->primary());

    $expectRefusal($this, 'UUID and ULID keys are not supported.');
});

it('stops on a users table without an id column', function () use ($expectRefusal, $replaceUsersTable): void {
    $this->sandbox = InstallSandbox::create();
    $replaceUsersTable(fn (Blueprint $table): mixed => $table->string('handle')->primary());

    $expectRefusal($this, 'The "users" table has no "id" column.');
});

it('stops on a users column Laraplate adds that exists with another type', function () use ($expectRefusal, $replaceUsersTable): void {
    $this->sandbox = InstallSandbox::create();
    $replaceUsersTable(function (Blueprint $table): void {
        $table->id();
        $table->integer('preferences')->nullable();
        $table->text('two_factor_secret')->nullable();
    });

    $expectRefusal($this, 'The "users.preferences" column is "integer", and Laraplate adds it as json.');
});

it('passes a users table that already has the Fortify two-factor columns', function () use ($replaceUsersTable): void {
    $this->sandbox = InstallSandbox::create();
    $replaceUsersTable(function (Blueprint $table): void {
        $table->id();
        $table->text('two_factor_secret')->nullable();
        $table->text('two_factor_recovery_codes')->nullable();
        $table->timestamp('two_factor_confirmed_at')->nullable();
    });

    expect(new InstallPreflight($this->facts, Schema::getConnection()->getSchemaBuilder(), $this->sandbox->path())->check())->toBe([]);
});

it('compares an existing users column by the family of its type', function (string $family, array $column, bool $expected): void {
    expect(Laraplate\Core\Database\UsersTableColumns::compatible($family, $column))->toBe($expected);
})->with([
    'mysql text' => ['text', ['type_name' => 'text', 'type' => 'text'], true],
    'mysql varchar for a text' => ['text', ['type_name' => 'varchar', 'type' => 'varchar(255)'], false],
    'sqlsrv nvarchar(max) for a text' => ['text', ['type_name' => 'nvarchar', 'type' => 'nvarchar(max)'], true],
    'pgsql timestamp' => ['datetime', ['type_name' => 'timestamp', 'type' => 'timestamp(0) without time zone'], true],
    'mysql datetime' => ['datetime', ['type_name' => 'datetime', 'type' => 'datetime'], true],
    'a date for a datetime' => ['datetime', ['type_name' => 'date', 'type' => 'date'], false],
    'mysql tinyint(1)' => ['boolean', ['type_name' => 'tinyint', 'type' => 'tinyint(1)'], true],
    'pgsql bool' => ['boolean', ['type_name' => 'bool', 'type' => 'boolean'], true],
    'mariadb json as longtext' => ['json', ['type_name' => 'longtext', 'type' => 'longtext'], true],
    'an integer for json' => ['json', ['type_name' => 'integer', 'type' => 'integer'], false],
    'unsigned bigint' => ['big_integer', ['type_name' => 'bigint', 'type' => 'bigint unsigned'], true],
    'varchar for a string' => ['string', ['type_name' => 'varchar', 'type' => 'varchar(255)'], true],
]);

it('stops when no users migration exists', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create(usersMigration: false);
    Schema::disableForeignKeyConstraints();
    Schema::dropIfExists('users');

    $expectRefusal($this, 'There is no "users" table and no migration in database/migrations creates it.');
});

it('passes without a users table when a migration creates it, by file name or by content', function (string $file, string $body): void {
    $this->sandbox = InstallSandbox::create(usersMigration: false);
    Schema::disableForeignKeyConstraints();
    Schema::dropIfExists('users');
    $this->sandbox->write('database/migrations/' . $file, $body);

    $this->artisan('laraplate:install', ['--patch-user' => true, '--no-interaction' => true])->assertSuccessful();
})->with([
    'by file name' => ['2020_01_01_000000_create_users_table.php', "<?php\n"],
    'by content' => ['2020_01_01_000000_people.php', "<?php\nSchema::create(\"users\", function () {});\n"],
]);

it('does not take another table for a users migration', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create(usersMigration: false);
    Schema::disableForeignKeyConstraints();
    Schema::dropIfExists('users');
    $this->sandbox->write('database/migrations/2020_01_01_000000_create_user_roles_table.php', "<?php\nSchema::create('user_roles', fn () => 1);\n");

    $expectRefusal($this, 'There is no "users" table');
});

it('refuses with a reason when the database cannot be reached, keeping the earlier reasons', function (): void {
    $this->sandbox = InstallSandbox::create();
    $this->facts->php = '8.4.9';
    config()->set('database.connections.unreachable', ['driver' => 'mysql', 'host' => '192.0.2.1', 'port' => 1, 'database' => 'secretdb', 'username' => 'secretuser', 'password' => 'secretpass', 'options' => [PDO::ATTR_TIMEOUT => 1]]);
    $default = config('database.default');
    config()->set('database.default', 'unreachable');
    DB::purge('unreachable');

    try {
        $before = $this->sandbox->hash();

        $this->artisan('laraplate:install')
            ->expectsOutputToContain('PHP 8.5.0 or newer is required')
            ->expectsOutputToContain('The database connection "unreachable" (mysql) could not be reached')
            ->doesntExpectOutputToContain('secretpass')
            ->doesntExpectOutputToContain('secretuser')
            ->doesntExpectOutputToContain('192.0.2.1')
            ->assertExitCode(1);

        expect($this->sandbox->hash())->toBe($before);
    } finally {
        config()->set('database.default', $default);
        DB::purge('unreachable');
    }
});

it('passes the preflight of a default Laravel application and changes none of its files', function (): void {
    $this->sandbox = InstallSandbox::create();
    $files = ['composer.json', 'app/Models/User.php', 'config/app.php', 'database/migrations/0001_01_01_000000_create_users_table.php'];
    $before = array_map(fn (string $file): string => (string) file_get_contents($this->sandbox->path($file)), $files);

    // The preflight passes; without interaction the run then stops at the user model, which needs --patch-user.
    $this->artisan('laraplate:install', ['--no-interaction' => true])
        ->expectsOutputToContain('app/Models/User.php was not changed: the run is not interactive. Run php artisan laraplate:install --patch-user')
        ->assertExitCode(1);

    expect(array_map(fn (string $file): string => (string) file_get_contents($this->sandbox->path($file)), $files))->toBe($before);
});

it('prints the report under --pretend and writes nothing', function (): void {
    $this->sandbox = InstallSandbox::create();
    $before = $this->sandbox->hash();

    $this->artisan('laraplate:install', ['--pretend' => true, '--no-interaction' => true])
        ->expectsOutputToContain('Pretend run: nothing was written.')
        ->assertSuccessful();

    expect($this->sandbox->hash())->toBe($before);
});

it('accepts the id column each engine reports for $table->id()', function (array $column, string $driver, bool $expected): void {
    expect(InstallPreflight::isIdentityKey($column, $driver))->toBe($expected);
})->with([
    'sqlite integer' => [['type_name' => 'integer', 'type' => 'integer', 'auto_increment' => true, 'nullable' => false], 'sqlite', true],
    'sqlite integer without autoincrement' => [['type_name' => 'integer', 'type' => 'integer', 'auto_increment' => false, 'nullable' => false], 'sqlite', false],
    'sqlite varchar' => [['type_name' => 'varchar', 'type' => 'varchar', 'auto_increment' => false, 'nullable' => false], 'sqlite', false],
    'mysql bigint unsigned' => [['type_name' => 'bigint', 'type' => 'bigint unsigned', 'auto_increment' => true, 'nullable' => false], 'mysql', true],
    'mariadb old display width' => [['type_name' => 'bigint', 'type' => 'bigint(20) unsigned', 'auto_increment' => true, 'nullable' => false], 'mariadb', true],
    'mysql signed bigint' => [['type_name' => 'bigint', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false], 'mysql', false],
    'mysql int unsigned' => [['type_name' => 'int', 'type' => 'int unsigned', 'auto_increment' => true, 'nullable' => false], 'mysql', false],
    'mysql char(36)' => [['type_name' => 'char', 'type' => 'char(36)', 'auto_increment' => false, 'nullable' => false], 'mysql', false],
    'mysql char(26)' => [['type_name' => 'char', 'type' => 'char(26)', 'auto_increment' => false, 'nullable' => false], 'mariadb', false],
    'pgsql bigserial' => [['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false, 'default' => "nextval('users_id_seq'::regclass)"], 'pgsql', true],
    'pgsql identity' => [['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false, 'default' => null], 'pgsql', true],
    'pgsql plain bigint with a default' => [['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false, 'default' => '0'], 'pgsql', false],
    'pgsql uuid' => [['type_name' => 'uuid', 'type' => 'uuid', 'auto_increment' => false, 'nullable' => false, 'default' => null], 'pgsql', false],
    'pgsql char(26)' => [['type_name' => 'bpchar', 'type' => 'character(26)', 'auto_increment' => false, 'nullable' => false, 'default' => null], 'pgsql', false],
    'sqlsrv bigint identity' => [['type_name' => 'bigint', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false], 'sqlsrv', true],
    'sqlsrv bigint without identity' => [['type_name' => 'bigint', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false], 'sqlsrv', false],
    'sqlsrv uniqueidentifier' => [['type_name' => 'uniqueidentifier', 'type' => 'uniqueidentifier', 'auto_increment' => false, 'nullable' => false], 'sqlsrv', false],
    'unknown driver bigint' => [['type_name' => 'bigint', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false], 'db2', true],
]);

it('does not accept a pgsql identity guess when the id is not the whole primary key', function (): void {
    $column = ['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false, 'default' => null];

    expect(InstallPreflight::isIdentityKey($column, 'pgsql', primary: false))->toBeFalse();
});

it('binds the runtime contracts', function (): void {
    $this->app->forgetInstance(PlatformFacts::class);
    $this->app->offsetUnset(PlatformFacts::class);
    $this->app->register(Laraplate\Core\Install\LaraplateBootstrapServiceProvider::class, true);

    expect(app(PlatformFacts::class))->toBeInstanceOf(RuntimePlatformFacts::class)
        ->and(app(ProcessRunner::class))->toBeInstanceOf(SymfonyProcessRunner::class);
});

it('reads the real platform', function (): void {
    $facts = app(RuntimePlatformFacts::class);

    expect($facts->phpVersion())->toBe(PHP_VERSION)
        ->and($facts->laravelVersion())->toBe(app()->version())
        ->and($facts->loadedExtensions())->toContain('json')
        ->and($facts->isInstalled('laravel/framework'))->toBeTrue()
        ->and($facts->isInstalled('laravel/breeze'))->toBeFalse();
});

it('runs a child process and reports its result', function (): void {
    $runner = new SymfonyProcessRunner();

    $ok = $runner->run([PHP_BINARY, '-r', 'echo "out"; fwrite(STDERR, "err");'], sys_get_temp_dir());
    $failed = $runner->run([PHP_BINARY, '-r', 'exit(3);'], sys_get_temp_dir());

    expect($ok->successful())->toBeTrue()
        ->and($ok->output)->toBe('out')
        ->and($ok->errorOutput)->toBe('err')
        ->and($failed->exitCode)->toBe(3)
        ->and($failed->successful())->toBeFalse();
});

it('answers a fake runner from its queue and records the calls', function (): void {
    $runner = new FakeProcessRunner([new ProcessResult(2, '', 'boom')]);

    expect($runner->run(['composer', 'require', 'x/y'], '/app')->exitCode)->toBe(2)
        ->and($runner->run(['php', 'artisan'], '/app')->exitCode)->toBe(0)
        ->and($runner->calls)->toHaveCount(2)
        ->and($runner->calls[0])->toBe(['command' => ['composer', 'require', 'x/y'], 'cwd' => '/app']);
});

it('collects planned writes as unified diffs and instructions', function (): void {
    $report = new InstallReport();

    expect($report->isEmpty())->toBeTrue();

    $report->planFile('config/app.php', "a\nb\nc\n", "a\nB\nc\n");
    $report->planFile('new.txt', '', "one\n");
    $report->instruct('Run: php artisan migrate');

    expect($report->writes()['config/app.php'])->toBe("--- a/config/app.php\n+++ b/config/app.php\n@@ -1,3 +1,3 @@\n a\n-b\n+B\n c\n")
        ->and($report->writes()['new.txt'])->toBe("--- /dev/null\n+++ b/new.txt\n@@ -0,0 +1,1 @@\n+one\n")
        ->and($report->instructions())->toBe(['Run: php artisan migrate'])
        ->and($report->lines())->toContain('+B', 'Run: php artisan migrate')
        ->and($report->isEmpty())->toBeFalse();
});

it('shows a pure deletion and an unchanged file', function (): void {
    expect(InstallReport::diff('f', "a\nb\n", "a\n"))->toBe("--- a/f\n+++ b/f\n@@ -1,2 +1,1 @@\n a\n-b\n")
        ->and(InstallReport::diff('f', "a\n", "a\n"))->toBe('');
});
