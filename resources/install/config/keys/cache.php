<?php

declare(strict_types=1);

/*
| The keys of config/cache.php that Laraplate is tested with. The file stays the application's: the install command
| prints each key the application sets otherwise, and never changes the file. The Redis connections `cache` and
| `sessions` are Laraplate's, in its config/database.php.
*/
return [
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
