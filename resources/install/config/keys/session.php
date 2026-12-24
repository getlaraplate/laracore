<?php

declare(strict_types=1);

/*
| The keys of config/session.php that Laraplate is tested with: the sessions live on the Redis connection `sessions`,
| through the cache store of the same name. The file stays the application's: the install command prints each key
| the application sets otherwise, and never changes the file.
*/
return [
    'driver' => env('SESSION_DRIVER', 'redis'),
    'connection' => env('SESSION_CONNECTION', 'sessions'),
    'store' => env('SESSION_STORE', 'sessions'),
];
