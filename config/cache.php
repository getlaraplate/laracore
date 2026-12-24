<?php

declare(strict_types=1);

return [
    /*
    | Named TTLs, in seconds, used throughout Laraplate: services reference them by name rather than hardcoding a number.
    |
    | short   — volatile data (rate limits, temporary flags)
    | medium  — default API responses, short-lived aggregates
    | long    — ACL resolution, search plans, session data
    | day     — geocoding results, infrequently-changing data
    | forever — version strategies, settings (invalidated on change)
    */
    'duration' => [
        'short' => env('CACHE_DURATION_SHORT', 10),
        'medium' => env('CACHE_DURATION_MEDIUM', 300),
        'long' => env('CACHE_DURATION_LONG', 3600),
        'day' => 86400,
        'forever' => null,
    ],
];
