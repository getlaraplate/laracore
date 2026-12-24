<?php

declare(strict_types=1);

/*
| The keys of config/queue.php that Laraplate is tested with. The file stays the application's: the install command
| prints each key the application sets otherwise, and never changes the file.
|
| retry_after of the Redis queue stays above the longest Horizon supervisor timeout, 960 seconds in the Horizon
| template, so that a long job is never handed to a second worker while the first still runs. after_commit dispatches
| a job queued inside a transaction only once the transaction commits.
*/
return [
    'connections' => [
        'database' => [
            'after_commit' => true,
        ],
        'beanstalkd' => [
            'after_commit' => true,
        ],
        'sqs' => [
            'after_commit' => true,
        ],
        'redis' => [
            'connection' => env('REDIS_QUEUE_CONNECTION', 'queues'),
            'retry_after' => (int) env('REDIS_QUEUE_RETRY_AFTER', 1000),
            'after_commit' => true,
        ],
    ],
];
