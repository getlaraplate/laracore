<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Easi\DB2\DB2ServiceProvider;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Support\Db2Drivers;

/**
 * A connection a test declares while it runs, beside the connection of the suite.
 *
 * Laravel resolves the drivers it ships by their name, but easi-power/laravel-db2 extends the database manager once
 * per Db2 connection configured when its provider registers, so a Db2 connection declared later has no resolver and
 * fails with "Unsupported driver". For a Db2 driver the provider is registered again, which extends the manager for
 * every Db2 connection configured by then, the new one included.
 */
final class RuntimeConnection
{
    /**
     * @param  array<string, mixed>  $config
     */
    public static function declare(string $name, array $config): Connection
    {
        config()->set('database.connections.' . $name, $config);

        $driver = $config['driver'] ?? null;

        if (is_string($driver) && Db2Drivers::is($driver)) {
            app()->register(DB2ServiceProvider::class, true);
        }

        return DB::connection($name);
    }
}
