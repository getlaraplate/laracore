<?php

declare(strict_types=1);

/*
| The keys of config/cache.php that Laraplate is tested with. The file stays the application's: the install command
| prints each key the application sets otherwise, and never changes the file. The Redis connections `cache` and
| `sessions` are Laraplate's, in its config/database.php.
|
| serializable_classes stays null, as Laravel reads a missing key: every class may be unserialized from the cache.
| Laraplate caches models, collections of models, enums and dates (the MES device map, the dynamic entities and
| others), and those hold further objects, relations and cast values among them. Laravel 13's skeleton sets false,
| which reads each of them back as __PHP_Incomplete_Class. An allow-list would have to name every model of every
| module and of the application, and each class a model may hold: one missed class breaks a read silently. Only
| what can write to the cache store can plant a payload, so keep that store private to the application.
*/
return [
    'serializable_classes' => null,
    'stores' => [
        'redis' => [
            'connection' => env('REDIS_CACHE_CONNECTION', 'cache'),
        ],
        'sessions' => [
            'driver' => 'redis',
            'connection' => 'sessions',
            'lock_connection' => 'sessions',
        ],
    ],
];
