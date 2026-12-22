<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Database connections Laraplate adds
|--------------------------------------------------------------------------
|
| Merged under `database`: the application's config/database.php wins for
| every key it sets. Oracle (yajra/laravel-oci8) and IBM Db2 for i and for
| LUW are there for the ERP sources and imports; the Redis connections keep
| the cache, the queues and the sessions in separate databases and prefixes.
|
| Modules register after the module activator has opened the default
| database connection and the default cache store: a connection that the
| application uses as its default, or that its default cache store uses,
| must be declared in the application's own file.
|
*/

return [
    'connections' => [
        'oracle' => [
            'driver' => 'oracle',
            'tns' => env('DB_TNS', ''),
            'host' => env('DB_HOST', ''),
            'port' => env('DB_PORT', '1521'),
            'database' => env('DB_DATABASE', ''),
            'service_name' => env('DB_SERVICE_NAME', ''),
            'username' => env('DB_USERNAME', ''),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'AL32UTF8'),
            'prefix' => env('DB_PREFIX', ''),
            'prefix_schema' => env('DB_SCHEMA_PREFIX', ''),
            'edition' => env('DB_EDITION', 'ora$base'),
            'server_version' => env('DB_SERVER_VERSION', '11g'),
            'load_balance' => env('DB_LOAD_BALANCE', 'yes'),
            'dynamic' => [],
            'max_name_len' => env('ORA_MAX_NAME_LEN', 128),
        ],

        'db2' => [
            'driver' => env('DB2_DRIVER', 'db2_ibmi_odbc'),
            'driverName' => env('DB2_ODBC_DRIVER', '{IBM i Access ODBC Driver}'),
            'host' => env('DB_HOST', ''),
            'port' => env('DB_PORT', '446'),
            'database' => env('DB_DATABASE', ''),
            'username' => env('DB_USERNAME', ''),
            'password' => env('DB_PASSWORD', ''),
            'prefix' => env('DB_PREFIX', ''),
            'schema' => env('DB_SCHEMA', ''),
            'quote_reserved_words' => true,
            'schema_transactions' => true,
            // CCSID of new character and text columns, 1208 = UTF-8; lengths stay in bytes. The driver parses it
            // strictly: an integer, or empty (DB2_CCSID=) to leave columns to the system default.
            'ccsid' => env('DB2_CCSID', 1208),
            'date_format' => 'Y-m-d H:i:s',
            'version' => env('DB2_SERVER_VERSION', '7.5'),
            'odbc_keywords' => [
                'CommitMode' => env('DB2_COMMIT_MODE', 2),
                'Naming' => 0,
                'CCSID' => 1208,
                'DateFormat' => 5,
                'TimeFormat' => 0,
                'DefaultLibraries' => env('DB_SCHEMA', ''),
            ],
            'options' => [
                PDO::ATTR_CASE => PDO::CASE_LOWER,
            ],
        ],

        // Db2 for LUW through pdo_odbc. The ibm-db2 build of pdo_odbc ignores DRIVER=, so driverName may stay empty;
        // it is needed only through unixODBC with an ODBC64 libdb2o.so. The database codeset is UTF-8: no ccsid.
        'db2_luw' => [
            'driver' => 'db2_expressc_odbc',
            'driverName' => env('DB2_LUW_ODBC_DRIVER', ''),
            'host' => env('DB_HOST', ''),
            'port' => env('DB_PORT', '50000'),
            'database' => env('DB_DATABASE', ''),
            'username' => env('DB_USERNAME', ''),
            'password' => env('DB_PASSWORD', ''),
            'prefix' => env('DB_PREFIX', ''),
            'schema' => env('DB_SCHEMA', ''),
            'quote_reserved_words' => true,
            'schema_transactions' => true,
            'date_format' => 'Y-m-d H:i:s',
            'options' => [
                PDO::ATTR_CASE => PDO::CASE_LOWER,
            ],
        ],
    ],

    'redis' => [
        'cache' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_CACHE_DB', '1'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laraplate')) . ':cache:'),
        ],

        'queues' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_QUEUE_DB', '2'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laraplate')) . ':queues:'),
        ],

        'sessions' => [
            'url' => env('REDIS_URL'),
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'username' => env('REDIS_USERNAME'),
            'password' => env('REDIS_PASSWORD'),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_SESSION_DB', '3'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laraplate')) . ':sessions:'),
        ],
    ],
];
