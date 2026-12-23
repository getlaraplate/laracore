<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Laraplate\Core\Database\Oracle\OracleConnectionResolver;
use Laraplate\Core\Database\Oracle\OracleSchemaGrammar;
use Laraplate\Core\Install\LaraplateBootstrapServiceProvider;
use Yajra\Oci8\Oci8Connection;
use Yajra\Oci8\Schema\Grammars\OracleGrammar;

/*
 * yajra/laravel-oci8 compiles every dateTime() as a DATE and sets a session timestamp format without a fraction, so a
 * dateTime($column, 3) lost its milliseconds on Oracle and a value with a fraction was refused (ORA-01830). Core wraps
 * the oracle resolver: a dateTime() with a precision becomes a timestamp(p) and the session format carries three
 * digits. These checks compile and resolve without a server; the engines group proves the values on Oracle.
 */

/**
 * An Oracle connection over a PDO that is never opened.
 *
 * @param  array<string, mixed>  $config
 */
function unopened_oracle_connection(array $config = []): Oci8Connection
{
    return new Oci8Connection(static fn (): never => throw new LogicException('No Oracle server in this test.'), '', '', ['driver' => 'oracle', 'username' => 'laraplate', ...$config]);
}

/**
 * The statement Oracle gets to create a table of the columns, with the grammar class given.
 *
 * @param  class-string<OracleGrammar>  $grammar
 */
function oracle_create_sql(string $grammar, Closure $columns): string
{
    $connection = unopened_oracle_connection();
    $connection->setSchemaGrammar(new $grammar($connection));
    $blueprint = new Blueprint($connection, 'om_moments', $columns);
    $blueprint->create();

    return implode("\n", $blueprint->toSql());
}

/**
 * Runs the callback with the connection resolvers it changes put back afterwards.
 */
function with_connection_resolvers(Closure $callback): void
{
    $resolvers = new ReflectionProperty(Connection::class, 'resolvers');
    $original = $resolvers->getValue();

    try {
        $callback();
    } finally {
        $resolvers->setValue(null, $original);
    }
}

it('compiles a dateTime with a precision as a timestamp of that precision on Oracle', function (Closure $column, string $type): void {
    $sql = oracle_create_sql(OracleSchemaGrammar::class, $column);

    expect($sql)->toContain($type);
})->with([
    'milliseconds' => [static fn (Blueprint $table): ColumnDefinition => $table->dateTime('at', 3), '"AT" timestamp(3) not null'],
    'nullable milliseconds' => [static fn (Blueprint $table): ColumnDefinition => $table->dateTime('at', 3)->nullable(), '"AT" timestamp(3) null'],
    'microseconds' => [static fn (Blueprint $table): ColumnDefinition => $table->dateTime('at', 6), '"AT" timestamp(6) not null'],
    'whole seconds stay a date' => [static fn (Blueprint $table): ColumnDefinition => $table->dateTime('at'), '"AT" date not null'],
    'precision 0 stays a date' => [static fn (Blueprint $table): ColumnDefinition => $table->dateTime('at', 0), '"AT" date not null'],
    'timestamp unchanged' => [static fn (Blueprint $table): ColumnDefinition => $table->timestamp('at'), '"AT" timestamp(0) not null'],
    'date unchanged' => [static fn (Blueprint $table): ColumnDefinition => $table->date('at'), '"AT" date not null'],
    'timestamp with time zone unchanged' => [static fn (Blueprint $table): ColumnDefinition => $table->dateTimeTz('at', 3), '"AT" timestamp(3) with time zone not null'],
]);

it('compiles a dateTime with a precision as a date with the grammar of yajra alone', function (): void {
    expect(oracle_create_sql(OracleGrammar::class, static fn (Blueprint $table): ColumnDefinition => $table->dateTime('at', 3)))->toContain('"AT" date not null');
});

it('gives the connection the millisecond grammar and the millisecond session format', function (): void {
    $seen = new ArrayObject;
    $resolver = new OracleConnectionResolver(static function (Closure|PDO $pdo, string $database, string $prefix, array $config) use ($seen): Connection {
        $seen['config'] = $config;

        return unopened_oracle_connection($config);
    });

    $connection = $resolver(static fn (): null => null, '', '', ['driver' => 'oracle', 'sessionVars' => ['NLS_NUMERIC_CHARACTERS' => '.,']]);

    expect($connection->getSchemaGrammar())->toBeInstanceOf(OracleSchemaGrammar::class)
        ->and($seen['config']['sessionVars'])->toBe(['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF3', 'NLS_NUMERIC_CHARACTERS' => '.,']);
});

it('keeps a timestamp format the connection configures itself', function (): void {
    $seen = new ArrayObject;
    $resolver = new OracleConnectionResolver(static function (Closure|PDO $pdo, string $database, string $prefix, array $config) use ($seen): Connection {
        $seen['config'] = $config;

        return unopened_oracle_connection($config);
    });

    $resolver(static fn (): null => null, '', '', ['driver' => 'oracle', 'sessionVars' => ['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF6']]);

    expect($seen['config']['sessionVars'])->toBe(['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF6']);
});

it('wraps the registered oracle resolver once', function (): void {
    with_connection_resolvers(static function (): void {
        $calls = new ArrayObject;
        $driver = static function (Closure|PDO $pdo, string $database, string $prefix, array $config) use ($calls): Connection {
            $calls[] = $config['sessionVars'];

            return unopened_oracle_connection($config);
        };
        Connection::resolverFor('oracle', $driver);

        OracleConnectionResolver::wrapRegistered();
        OracleConnectionResolver::wrapRegistered();
        $registered = Connection::getResolver('oracle');
        $connection = $registered?->__invoke(static fn (): null => null, '', '', ['driver' => 'oracle']);

        // A second wrapper over the first would set the same session format, so only the closure the outer
        // wrapper calls tells one wrap from two.
        $wrapper = $registered === null ? null : new ReflectionFunction($registered)->getClosureThis();

        expect($wrapper)->toBeInstanceOf(OracleConnectionResolver::class)
            ->and(new ReflectionProperty(OracleConnectionResolver::class, 'resolver')->getValue($wrapper))->toBe($driver)
            ->and($connection?->getSchemaGrammar())->toBeInstanceOf(OracleSchemaGrammar::class)
            ->and($calls->getArrayCopy())->toBe([['NLS_TIMESTAMP_FORMAT' => 'YYYY-MM-DD HH24:MI:SS.FF3']]);
    });
});

it('registers no oracle resolver when the driver registered none', function (): void {
    with_connection_resolvers(static function (): void {
        $resolvers = new ReflectionProperty(Connection::class, 'resolvers');
        $resolvers->setValue(null, array_diff_key($resolvers->getValue(), ['oracle' => true]));

        OracleConnectionResolver::wrapRegistered();

        expect(Connection::getResolver('oracle'))->toBeNull();
    });
});

it('wraps the oracle resolver when Core registers the oci8 driver', function (): void {
    with_connection_resolvers(static function (): void {
        app()->instance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING, static fn (string $extension): bool => $extension === 'oci8');

        try {
            LaraplateBootstrapServiceProvider::registerDatabaseDrivers(app());
            $resolver = Connection::getResolver('oracle');

            expect($resolver)->not->toBeNull()
                ->and(new ReflectionFunction($resolver)->getClosureThis())->toBeInstanceOf(OracleConnectionResolver::class);
        } finally {
            app()->forgetInstance(LaraplateBootstrapServiceProvider::EXTENSION_CHECK_BINDING);
        }
    });
});
