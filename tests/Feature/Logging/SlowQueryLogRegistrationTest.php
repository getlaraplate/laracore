<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laraplate\Core\Logging\SlowQueryLogger;
use Laraplate\Core\Providers\CoreServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Runs the provider's registration of the slow query log again, after the test changed the switch.
 */
function register_slow_query_log(): void
{
    $provider = app()->getProvider(CoreServiceProvider::class);

    (fn () => $this->registerSlowQueryLog())->call($provider);
}

/**
 * @return list<mixed>
 */
function slow_query_listeners(): array
{
    return Event::getRawListeners()[QueryExecuted::class] ?? [];
}

it('registers no listener while the log is disabled', function (): void {
    config()->set('core.slow_query_log.enabled', false);

    register_slow_query_log();

    expect(slow_query_listeners())->not->toContain([SlowQueryLogger::class, 'handle']);
});

it('logs a real slow query end to end when enabled', function (): void {
    config()->set('core.slow_query_log.enabled', true);
    config()->set('core.slow_query_log.threshold_ms', -1);

    $written = [];
    $channel = Mockery::mock(LoggerInterface::class);
    $channel->shouldReceive('warning')->andReturnUsing(function (string $message, array $context = []) use (&$written): void {
        $written[] = $context;
    });
    Log::shouldReceive('channel')->with('slow_queries')->andReturn($channel);

    register_slow_query_log();
    DB::select('select 1 as one where 1 = ?', [1]);

    expect(slow_query_listeners())->toContain([SlowQueryLogger::class, 'handle'])
        ->and($written)->not->toBe([])
        ->and($written[0]['sql'])->toBe('select 1 as one where 1 = ?')
        ->and($written[0]['binding_count'])->toBe(1);
});

it('keeps one logger for the whole process so its guards persist between queries', function (): void {
    expect(app(SlowQueryLogger::class))->toBe(app(SlowQueryLogger::class));
});
