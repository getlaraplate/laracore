<?php

declare(strict_types=1);

use Hedii\LaravelGelfLogger\Processors\RenameIdFieldProcessor;
// use Monolog\Formatter\GelfMessageFormatter;
use Laraplate\Core\Logging\GelfAdditionalInfoProcessor;
use Laraplate\Core\Logging\GelfLoggerFactory;

return [
    'channels' => [
        'gelf' => [
            'driver' => 'custom',
            'level' => env('GELF_LEVEL', 'error'),
            'via' => GelfLoggerFactory::class,
            'host' => env('GELF_URL'),
            'port' => env('GELF_PORT', 12201),
            // 'password' => env('GELF_PASSWORD'),
            // 'formatter' => GelfMessageFormatter::class,
            'processors' => [
                [
                    GelfAdditionalInfoProcessor::class,
                    RenameIdFieldProcessor::class,
                ],
            ],
        ],
        'slow_queries' => [
            'driver' => 'daily',
            'path' => storage_path('logs/slow-queries.log'),
            'level' => 'warning',
            'days' => 14,
        ],
    ],
];
