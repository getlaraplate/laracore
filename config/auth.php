<?php

declare(strict_types=1);

return [
    // The backoffice panel signs in through `admin`, the `/api/v1` bearer requests through `api` (Sanctum).
    'guards' => [
        'admin' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
        'api' => [
            'driver' => 'sanctum',
            'provider' => 'users',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', App\Models\User::class),
        ],
    ],
];
