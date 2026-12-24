<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Oracle;

use Closure;
use Illuminate\Database\Connection;
use PDO;
use ReflectionFunction;
use Yajra\Oci8\Oci8Connection;

/**
 * Wraps the `oracle` connection resolver of yajra/laravel-oci8, so that an Oracle connection stores and reads
 * milliseconds unless its own configuration sets the session format.
 *
 * - The connection compiles migrations with {@see OracleSchemaGrammar}, so a `dateTime()` with a precision is a
 *   `timestamp(p)`.
 * - The session's `NLS_TIMESTAMP_FORMAT` carries three fraction digits. yajra sets it to whole seconds, so Oracle
 *   refused a string with a fraction for a TIMESTAMP (ORA-01830) and printed a TIMESTAMP without its fraction.
 *   With `.FF3` it reads a value with up to three digits or none, and prints three digits: a `timestamp(0)`, the
 *   column of `timestamps()` and `softDeletes()`, reads as `2026-01-02 10:11:12.000`, which Eloquent parses as it
 *   parses any date. DATE columns follow `NLS_DATE_FORMAT`, which is not changed.
 *
 * A connection's own `sessionVars` or `session` entry for `NLS_TIMESTAMP_FORMAT` still wins. yajra's
 * `config/oracle.php`, packaged or published, sets one without a fraction, so a connection configured from it keeps
 * whole seconds. With `skip_session_vars` yajra sets no session variable at all, and the database's own format
 * applies. The grammar is set either way. The install preflight warns in both cases when MES is installed.
 *
 * The grammar is set on the connection instance. `Connection::__clone()` gives a clone the default schema grammar
 * again, yajra's, so a clone compiles a `dateTime()` with a precision as a `date`. Nothing in Laraplate clones a
 * connection. A subclass of `Oci8Connection` overriding `getDefaultSchemaGrammar()` would survive a clone, at the
 * price of repeating yajra's resolver body: accepted as a limitation.
 */
final readonly class OracleConnectionResolver
{
    /**
     * The session's timestamp format: the one yajra sets, plus milliseconds.
     */
    public const string TIMESTAMP_FORMAT = 'YYYY-MM-DD HH24:MI:SS.FF3';

    /**
     * @param  Closure(Closure|PDO, string, string, array<string, mixed>): Connection  $resolver  the resolver it wraps
     */
    public function __construct(private Closure $resolver) {}

    /**
     * @param  array<string, mixed>  $config
     */
    public function __invoke(Closure|PDO $pdo, string $database, string $prefix, array $config): Connection
    {
        $sessionVars = $config['sessionVars'] ?? [];
        $config['sessionVars'] = ['NLS_TIMESTAMP_FORMAT' => self::TIMESTAMP_FORMAT, ...(is_array($sessionVars) ? $sessionVars : [])];

        $connection = ($this->resolver)($pdo, $database, $prefix, $config);

        if ($connection instanceof Oci8Connection) {
            $connection->setSchemaGrammar(new OracleSchemaGrammar($connection));
        }

        return $connection;
    }

    /**
     * Wrap the registered `oracle` resolver, once. Without one, nothing is registered.
     */
    public static function wrapRegistered(): void
    {
        $resolver = Connection::getResolver('oracle');

        if ($resolver === null || new ReflectionFunction($resolver)->getClosureThis() instanceof self) {
            return;
        }

        Connection::resolverFor('oracle', new self($resolver)(...));
    }
}
