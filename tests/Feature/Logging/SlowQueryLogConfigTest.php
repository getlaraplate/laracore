<?php

declare(strict_types=1);

it('declares the slow query log defaults and its channel', function (): void {
    expect(config('core.slow_query_log.enabled'))->toBeFalse()
        ->and(config('core.slow_query_log.threshold_ms'))->toBe(500)
        ->and(config('logging.channels.slow_queries.driver'))->toBe('daily');
});
