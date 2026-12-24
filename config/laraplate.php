<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Laraplate in the application
|--------------------------------------------------------------------------
|
| Merged under `laraplate`. `laraplate:install` publishes the application's
| own copy, config/laraplate.php, which wins for every key it sets.
|
*/

return [
    /*
    | The backoffice panel Core ships. It is registered only when `enabled` is true, and it is the application's
    | default panel only when `default` is true. `id` and `path` name it and place it, `guard` signs its users in
    | (Core's auth.php defines `admin`), and `vite_theme` is the application's Vite entry of the panel theme, or null.
    */
    'panel' => [
        'enabled' => false,
        'default' => false,
        'id' => 'admin',
        'path' => 'admin',
        'guard' => 'admin',
        'vite_theme' => null,
    ],
];
