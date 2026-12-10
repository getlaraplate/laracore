<?php

declare(strict_types=1);

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\RateLimiter;

it('keys the production indexing limit per worker process and keeps a shared global limit', function (): void {
    $original = app()->environment();
    app()->detectEnvironment(static fn (): string => 'production');

    try {
        $limits = RateLimiter::limiter('indexing')(new stdClass());
    } finally {
        app()->detectEnvironment(static fn (): string => $original);
    }

    expect($limits)->toHaveCount(2)
        ->and($limits[0])->toBeInstanceOf(Limit::class)
        ->and($limits[0]->key)->toStartWith('indexing.worker.')
        ->and($limits[0]->key)->toContain((string) getmypid())
        ->and($limits[0]->maxAttempts)->toBe((int) config('core.queue_rate_limits.indexing_per_worker'))
        ->and($limits[1]->key)->toBe('indexing.global')
        ->and($limits[1]->maxAttempts)->toBe((int) config('core.queue_rate_limits.indexing_global'));
});

it('ships the documented indexing rate defaults', function (): void {
    $limits = require base_path('Modules/Core/config/config.php');

    expect($limits['queue_rate_limits']['indexing_per_worker'])->toBeInt()
        ->and($limits['queue_rate_limits']['indexing_global'])->toBeInt();
});
