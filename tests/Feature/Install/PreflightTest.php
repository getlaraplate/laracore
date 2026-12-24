<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Install\ComposerModuleDependencies;
use Laraplate\Core\Install\Contracts\ModuleDependencies;
use Laraplate\Core\Install\Contracts\PlatformFacts;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\InstallPreflight;
use Laraplate\Core\Install\InstallReport;
use Laraplate\Core\Install\ProcessResult;
use Laraplate\Core\Install\RuntimePlatformFacts;
use Laraplate\Core\Install\SymfonyProcessRunner;
use Laraplate\Core\Tests\Stubs\Install\FakePlatformFacts;
use Laraplate\Core\Tests\Stubs\Install\FakeProcessRunner;
use Laraplate\Core\Tests\Stubs\Install\ThrowingSchemaBuilder;
use Laraplate\Core\Tests\Support\InstallSandbox;
use Yajra\Oci8\Oci8Connection;
use Yajra\Oci8\Oci8ServiceProvider;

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

/**
 * Create a users table with the key the callback builds, beside the real one, and return the schema builder that
 * sees it as `users`: a connection to the same database whose table prefix is the test's own. The real users table
 * stays, because on PostgreSQL and SQL Server the foreign keys of the other tables forbid dropping it, and on MySQL,
 * MariaDB and Oracle a drop would commit the test transaction. The table is dropped once the test ends. Call it
 * bound to the test.
 */
$ownUsersTable = function (Closure $key): Builder {
    $default = Schema::getConnection();
    config()->set('database.connections.preflight_users', [...$default->getConfig(), 'prefix' => $default->getTablePrefix() . 'pf_']);
    $schema = DB::connection('preflight_users')->getSchemaBuilder();
    $schema->dropIfExists('users');
    $schema->create('users', function (Blueprint $table) use ($key): void {
        $key($table);
        $table->string('name');
    });

    $this->beforeApplicationDestroyed(static function () use ($schema): void {
        $schema->dropIfExists('users');
        DB::purge('preflight_users');
    });

    return $schema;
};

/**
 * The preflight of an Oracle connection configured so, over a PDO that is never opened: the warnings read the
 * configuration only.
 *
 * @param  array<string, mixed>  $config
 */
$oraclePreflight = function (array $config): InstallPreflight {
    $connection = new Oci8Connection(static fn (): never => throw new LogicException('No Oracle server in this test.'), '', '', ['driver' => 'oracle', 'name' => 'oracle', ...$config]);

    return new InstallPreflight($this->facts, $connection->getSchemaBuilder(), base_path());
};

/**
 * The `sessionVars` of the `oracle` connection yajra/laravel-oci8 packages and publishes as `config/oracle.php`.
 *
 * @return array<string, string>
 */
$yajraSessionVars = static function (): array {
    /** @var array{oracle: array{sessionVars: array<string, string>}} $config */
    $config = require dirname((string) new ReflectionClass(Oci8ServiceProvider::class)->getFileName(), 2) . '/config/oracle.php';

    return $config['oracle']['sessionVars'];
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

it('stops on a users table without a name column, before anything is written', function () use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create();
    Schema::disableForeignKeyConstraints();
    Schema::dropIfExists('users');
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('first_name');
        $table->string('last_name');
    });
    Schema::enableForeignKeyConstraints();

    $expectRefusal($this, 'The "users" table has no "name" column. Laraplate derives each username from it, and its User model uses it.');
});

it('stops on usernames of the application that several rows share, and accepts distinct ones', function (array $usernames, ?string $reason) use ($expectRefusal): void {
    $this->sandbox = InstallSandbox::create();
    Schema::disableForeignKeyConstraints();
    Schema::dropIfExists('users');
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('username')->nullable();
    });
    Schema::enableForeignKeyConstraints();

    foreach ($usernames as $index => $username) {
        DB::table('users')->insert(['name' => 'User ' . $index, 'username' => $username]);
    }

    if ($reason !== null) {
        $expectRefusal($this, $reason);

        return;
    }

    expect(new InstallPreflight($this->facts, Schema::getConnection()->getSchemaBuilder(), $this->sandbox->path())->check())->toBe([]);
})->with([
    'two shared values' => [['ada', 'ada', 'grace', 'grace', 'linus'], 'The "users.username" column holds 2 values that several rows share'],
    'empty strings' => [['', '', 'linus'], 'The "users.username" column holds 1 value that several rows share'],
    'distinct and null' => [['ada', 'grace', null, null], null],
]);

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

it('accepts the types yajra/laravel-oci8 creates on oracle only', function (string $family, array $column, string $driver, bool $expected): void {
    expect(Laraplate\Core\Database\UsersTableColumns::compatible($family, $column, $driver))->toBe($expected);
})->with([
    'oracle date for a datetime' => ['datetime', ['type_name' => 'date', 'type' => 'date'], 'oracle', true],
    'oracle char(1) for a boolean' => ['boolean', ['type_name' => 'char', 'type' => 'char', 'length' => 1], 'oracle', true],
    'oracle char(10) for a boolean' => ['boolean', ['type_name' => 'char', 'type' => 'char', 'length' => 10], 'oracle', false],
    'oracle timestamp(6) for a datetime' => ['datetime', ['type_name' => 'timestamp(6)', 'type' => 'timestamp(6)'], 'oracle', true],
    'mysql date for a datetime' => ['datetime', ['type_name' => 'date', 'type' => 'date'], 'mysql', false],
    'mysql char(1) for a boolean' => ['boolean', ['type_name' => 'char', 'type' => 'char(1)', 'length' => 1], 'mysql', false],
]);

it('finds no conflict in the users table Laraplate migrated, on the database it runs on', function (): void {
    expect(Laraplate\Core\Database\UsersTableColumns::conflicts(Schema::getConnection()->getSchemaBuilder(), Laraplate\Core\Enums\CoreTables::Users->value))->toBe([]);
})->group('engines');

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
    'by content on a named connection' => ['2020_01_01_000000_people.php', "<?php\nSchema::connection('tenant')->create('users', function () {});\n"],
    'by content on the migration\'s own connection' => ['2020_01_01_000000_people.php', "<?php\nSchema::connection(\$this->getConnection())->create('users', function () {});\n"],
    'by content on a configured connection' => ['2020_01_01_000000_people.php', "<?php\nSchema::connection(config('database.default'))->create('users', function () {});\n"],
]);

it('looks for the users migration in the configured database path', function (): void {
    $this->sandbox = InstallSandbox::create(usersMigration: false);
    Schema::disableForeignKeyConstraints();
    Schema::dropIfExists('users');
    $original = $this->app->databasePath();
    $this->app->useDatabasePath($this->sandbox->path('storage/db'));

    try {
        $before = $this->sandbox->hash();

        $this->artisan('laraplate:install', ['--no-interaction' => true])
            ->expectsOutputToContain('There is no "users" table and no migration in storage/db/migrations creates it.')
            ->assertExitCode(1);

        expect($this->sandbox->hash())->toBe($before);

        $this->sandbox->write('storage/db/migrations/2020_01_01_000000_create_users_table.php', "<?php\n");

        $this->artisan('laraplate:install', ['--patch-user' => true, '--no-interaction' => true])->assertSuccessful();
    } finally {
        $this->app->useDatabasePath($original);
    }
});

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
    'pgsql bigint without a sequence' => [['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false, 'default' => null], 'pgsql', false],
    'pgsql plain bigint with a default' => [['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false, 'default' => '0'], 'pgsql', false],
    'pgsql uuid' => [['type_name' => 'uuid', 'type' => 'uuid', 'auto_increment' => false, 'nullable' => false, 'default' => null], 'pgsql', false],
    'pgsql char(26)' => [['type_name' => 'bpchar', 'type' => 'character(26)', 'auto_increment' => false, 'nullable' => false, 'default' => null], 'pgsql', false],
    'sqlsrv bigint identity' => [['type_name' => 'bigint', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false], 'sqlsrv', true],
    'sqlsrv bigint without identity' => [['type_name' => 'bigint', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false], 'sqlsrv', false],
    'sqlsrv uniqueidentifier' => [['type_name' => 'uniqueidentifier', 'type' => 'uniqueidentifier', 'auto_increment' => false, 'nullable' => false], 'sqlsrv', false],
    'oracle identity' => [['type_name' => 'number', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false], 'oracle', true],
    'oracle number(19) without identity' => [['type_name' => 'number', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false], 'oracle', false],
    'oracle raw(16)' => [['type_name' => 'raw', 'type' => 'raw', 'auto_increment' => false, 'nullable' => false], 'oracle', false],
    'unknown driver bigint' => [['type_name' => 'bigint', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false], 'db2', true],
]);

it('accepts a pgsql identity column by the sequence behind it', function (): void {
    $column = ['type_name' => 'int8', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false, 'default' => null];

    expect(InstallPreflight::isIdentityKey($column, 'pgsql', sequence: true))->toBeTrue()
        ->and(InstallPreflight::isIdentityKey($column, 'pgsql'))->toBeFalse()
        ->and(InstallPreflight::isIdentityKey(['type_name' => 'uuid', 'type' => 'uuid'], 'pgsql', sequence: true))->toBeFalse();
});

it('accepts an oracle key fed by the sequence yajra/laravel-oci8 creates', function (): void {
    $column = ['type_name' => 'number', 'type' => 'bigint', 'auto_increment' => false, 'nullable' => false, 'default' => null];

    expect(InstallPreflight::isIdentityKey($column, 'oracle', sequence: true))->toBeTrue()
        ->and(InstallPreflight::isIdentityKey(['type_name' => 'varchar2', 'type' => 'varchar2'], 'oracle', sequence: true))->toBeFalse();
});

it('accepts the key $table->id() creates on the database it runs on', function () use ($ownUsersTable): void {
    $this->sandbox = InstallSandbox::create();
    $schema = $ownUsersTable->call($this, static fn (Blueprint $table): mixed => $table->id());

    expect(new InstallPreflight($this->facts, $schema, $this->sandbox->path())->check())->toBe([]);
})->group('engines');

it('refuses a big integer key the application assigns itself, on the database it runs on', function () use ($ownUsersTable): void {
    $driver = Schema::getConnection()->getDriverName();

    if ($driver === 'sqlite') {
        $this->markTestSkipped('On SQLite an integer primary key is the rowid, which the engine assigns.');
    }

    $this->sandbox = InstallSandbox::create();
    $schema = $ownUsersTable->call($this, static fn (Blueprint $table): mixed => $table->unsignedBigInteger('id')->primary());

    expect(new InstallPreflight($this->facts, $schema, $this->sandbox->path())->check())
        ->toContain('The "users.id" column is "' . collect($schema->getColumns('users'))->firstWhere('name', 'id')['type'] . '". Laraplate needs an auto-incrementing unsigned big integer, as $table->id() creates; UUID and ULID keys are not supported.');
})->group('engines');

it('accepts a pgsql identity column', function () use ($ownUsersTable): void {
    if (Schema::getConnection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('An identity column is checked by its sequence on pgsql only.');
    }

    $this->sandbox = InstallSandbox::create();
    $schema = $ownUsersTable->call($this, static fn (Blueprint $table): mixed => $table->bigIncrements('id')->generatedAs()->always());

    expect(new InstallPreflight($this->facts, $schema, $this->sandbox->path())->check())->toBe([]);
})->group('engines');

it('warns when MES is installed on an Oracle connection whose session format has no fraction', function (array $config, string $warning) use ($oraclePreflight, $yajraSessionVars): void {
    if (($config['sessionVars'] ?? null) === 'yajra') {
        $config['sessionVars'] = $yajraSessionVars();
    }

    $warnings = $oraclePreflight->call($this, $config)->warnings(['getlaraplate/laracore', 'getlaraplate/larames']);

    expect($warnings)->toHaveCount(1)
        ->and($warnings[0])->toContain('The database connection "oracle" ' . $warning)
        ->and($warnings[0])->toContain('YYYY-MM-DD HH24:MI:SS.FF3');
})->with([
    'the sessionVars of yajra\'s config/oracle.php' => [['sessionVars' => 'yajra'], 'sets NLS_TIMESTAMP_FORMAT to "YYYY-MM-DD HH24:MI:SS", without a fraction'],
    'no sessionVars, yajra\'s default' => [[], 'sets NLS_TIMESTAMP_FORMAT to "YYYY-MM-DD HH24:MI:SS", without a fraction'],
    'session over sessionVars' => [['sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF3'], 'session' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS']], 'sets NLS_TIMESTAMP_FORMAT to "YYYY-MM-DD HH24:MI:SS", without a fraction'],
    'a key in lower case' => [['sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF3', 'nls_timestamp_format' => 'DD.MM.YYYY HH24:MI:SS']], 'sets NLS_TIMESTAMP_FORMAT to "DD.MM.YYYY HH24:MI:SS", without a fraction'],
    'skip_session_vars' => [['sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF3'], 'skip_session_vars' => true], 'sets "skip_session_vars"'],
]);

it('does not warn about the Oracle session format with a fraction, without MES or on another engine', function (array $config, array $packages) use ($oraclePreflight): void {
    expect($oraclePreflight->call($this, $config)->warnings($packages))->toBe([]);
})->with([
    'the format Core sets' => [['sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF3']], ['getlaraplate/larames']],
    'microseconds in session over whole seconds' => [['sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS'], 'session' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF6']], ['getlaraplate/larames']],
    'whole seconds without MES' => [['sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS']], ['getlaraplate/laracore', 'getlaraplate/laracms']],
    'skip_session_vars without MES' => [['skip_session_vars' => true], ['getlaraplate/laracore']],
]);

it('does not warn about a session format on a connection that is not Oracle', function (): void {
    config()->set('database.connections.preflight_whole_seconds', ['driver' => 'sqlite', 'database' => ':memory:', 'sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS']]);

    try {
        $schema = DB::connection('preflight_whole_seconds')->getSchemaBuilder();

        expect(new InstallPreflight($this->facts, $schema, base_path())->warnings(['getlaraplate/larames']))->toBe([]);
    } finally {
        DB::purge('preflight_whole_seconds');
    }
});

it('warns about the session format of a connection configured from yajra\'s config/oracle.php, and not about Core\'s, on Oracle', function () use ($yajraSessionVars): void {
    $default = Schema::getConnection();

    if ($default->getDriverName() !== 'oracle') {
        $this->markTestSkipped('Oracle sessions only.');
    }

    // A connection of the same credentials would share the session of the suite's (oci_connect() caches it), and
    // its session variables would apply to both: `cached` opens a session of its own.
    config()->set('database.connections.preflight_yajra', [...(array) config('database.connections.' . $default->getName()), 'sessionVars' => $yajraSessionVars(), 'options' => ['cached' => false]]);
    $yajra = DB::connection('preflight_yajra');
    $format = static fn (Connection $connection): mixed => $connection->scalar("select value from nls_session_parameters where parameter = 'NLS_TIMESTAMP_FORMAT'");

    try {
        expect($format($yajra))->toBe('YYYY-MM-DD HH24:MI:SS')
            ->and(new InstallPreflight($this->facts, $yajra->getSchemaBuilder(), base_path())->warnings(['getlaraplate/larames']))->toHaveCount(1)
            ->and($format($default))->toBe('YYYY-MM-DD HH24:MI:SS.FF3')
            ->and(new InstallPreflight($this->facts, $default->getSchemaBuilder(), base_path())->warnings(['getlaraplate/larames']))->toBe([]);
    } finally {
        DB::purge('preflight_yajra');
    }
})->group('engines');

it('prints the warning about the Oracle session format and goes on, on Oracle', function () use ($yajraSessionVars): void {
    $default = Schema::getConnection();

    if ($default->getDriverName() !== 'oracle') {
        $this->markTestSkipped('Oracle sessions only.');
    }

    $this->sandbox = InstallSandbox::create();
    config()->set('database.connections.preflight_yajra', [...(array) config('database.connections.' . $default->getName()), 'sessionVars' => $yajraSessionVars(), 'options' => ['cached' => false]]);
    DB::connection('preflight_yajra');
    $name = config('database.default');
    config()->set('database.default', 'preflight_yajra');

    try {
        $this->artisan('laraplate:install', ['--continue' => true, '--pretend' => true, '--no-interaction' => true, '--modules' => 'getlaraplate/laracore,getlaraplate/larames'])
            ->expectsOutputToContain('The database connection "preflight_yajra" sets NLS_TIMESTAMP_FORMAT to "YYYY-MM-DD HH24:MI:SS"')
            ->expectsOutputToContain('Pretend run: nothing was written.')
            ->assertSuccessful();
    } finally {
        config()->set('database.default', $name);
        DB::purge('preflight_yajra');
    }
})->group('engines');

it('binds the runtime contracts without registering the bootstrap provider again', function (): void {
    foreach ([PlatformFacts::class, ProcessRunner::class, ModuleDependencies::class] as $contract) {
        $this->app->offsetUnset($contract);
    }

    $providers = count($this->app->getLoadedProviders());

    (new Laraplate\Core\Install\LaraplateBootstrapServiceProvider($this->app))->register();

    expect(app(PlatformFacts::class))->toBeInstanceOf(RuntimePlatformFacts::class)
        ->and(app(ProcessRunner::class))->toBeInstanceOf(SymfonyProcessRunner::class)
        ->and(app(ModuleDependencies::class))->toBeInstanceOf(ComposerModuleDependencies::class)
        ->and(count($this->app->getLoadedProviders()))->toBe($providers);
});

it('reports a query error with the driver message and none of the connection details', function (): void {
    $this->sandbox = InstallSandbox::create();
    $pdo = new PDOException('SQLSTATE[08006] [7] connection to server at "db.internal" (10.9.8.7), port 5433 failed: FATAL: password authentication failed for user "secretuser" (secretpass) on secretdb');
    $connection = new PostgresConnection(static fn (): PDO => throw new LogicException('The stub schema never connects.'), 'secretdb', '', ['name' => 'tenant', 'driver' => 'pgsql', 'host' => ['db.internal', '10.9.8.7'], 'port' => 5433, 'database' => 'secretdb', 'username' => 'secretuser', 'password' => 'secretpass']);
    $schema = new ThrowingSchemaBuilder($connection, new QueryException('tenant', 'select 1', [], $pdo));

    $reasons = new InstallPreflight($this->facts, $schema, $this->sandbox->path())->check();

    expect($reasons)->toHaveCount(1)
        ->and($reasons[0])->toStartWith('The database connection "tenant" (pgsql) could not be reached, so the "users" table was not checked: SQLSTATE[08006] [7] connection to server at')
        ->and($reasons[0])->toContain('password authentication failed')
        ->and($reasons[0])->not->toContain('db.internal')
        ->and($reasons[0])->not->toContain('10.9.8.7')
        ->and($reasons[0])->not->toContain('secretuser')
        ->and($reasons[0])->not->toContain('secretpass')
        ->and($reasons[0])->not->toContain('secretdb')
        ->and($reasons[0])->not->toContain('SQL: select 1');
});

it('masks a short host, database or user name only where it stands alone, and a short password wherever it stands', function (): void {
    $this->sandbox = InstallSandbox::create();
    $pdo = new PDOException('SQLSTATE[08006] connection to server at "db" (10.9.8.7), port 5433 failed: database "a" does not exist for user u1 at db.internal, see the manual and pw7x');
    $connection = new PostgresConnection(static fn (): PDO => throw new LogicException('The stub schema never connects.'), 'a', '', ['name' => 'tenant', 'driver' => 'pgsql', 'host' => ['db', '10.9.8.7'], 'port' => 5433, 'database' => 'a', 'username' => 'u1', 'password' => 'pw']);
    $schema = new ThrowingSchemaBuilder($connection, new QueryException('tenant', 'select 1', [], $pdo));

    $reasons = new InstallPreflight($this->facts, $schema, $this->sandbox->path())->check();

    expect($reasons)->toBe([
        'The database connection "tenant" (pgsql) could not be reached, so the "users" table was not checked: SQLSTATE[08006] connection to server at "***" (***), port 5433 failed: database "***" does not exist for user *** at db.internal, see the manual and ***7x',
    ]);
});

it('lets an error that is not a database error surface', function (): void {
    $this->sandbox = InstallSandbox::create();
    $schema = new ThrowingSchemaBuilder(Schema::getConnection(), new LogicException('a bug in the inspection'));

    expect(fn (): array => new InstallPreflight($this->facts, $schema, $this->sandbox->path())->check())->toThrow(LogicException::class, 'a bug in the inspection');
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
