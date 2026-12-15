<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Core\Logging\SlowQueryLogger;
use Psr\Log\LoggerInterface;

beforeEach(function (): void {
    config()->set('core.slow_query_log.enabled', true);
    config()->set('core.slow_query_log.threshold_ms', 500);
    $this->argv = $_SERVER['argv'] ?? [];
});

afterEach(function (): void {
    $_SERVER['argv'] = $this->argv;
});

/**
 * A query event as the connection raises it.
 *
 * @param  list<mixed>  $bindings
 */
function slow_query_event(string $sql = 'select * from users where id = ?', array $bindings = [1], float $time = 600.0): QueryExecuted
{
    return new QueryExecuted($sql, $bindings, $time, DB::connection());
}

/**
 * Captures what is written to the slow_queries channel.
 *
 * @param  list<array{string, array<string, mixed>}>  $written
 */
function slow_query_channel(array &$written): LoggerInterface
{
    $channel = Mockery::mock(LoggerInterface::class);
    $channel->shouldReceive('warning')->andReturnUsing(function (string $message, array $context = []) use (&$written): void {
        $written[] = [$message, $context];
    });
    Log::shouldReceive('channel')->with('slow_queries')->andReturn($channel);

    return $channel;
}

it('logs a query over the threshold with its placeholders and binding count', function (): void {
    $written = [];
    slow_query_channel($written);

    (new SlowQueryLogger)->handle(slow_query_event('select * from users where id = ? and name = ?', [7, 'Ada'], 750.5));

    expect($written)->toHaveCount(1);
    [, $context] = $written[0];

    expect($context)->toHaveKeys(['connection', 'time_ms', 'sql', 'fingerprint', 'binding_count', 'origin'])
        ->and($context['sql'])->toBe('select * from users where id = ? and name = ?')
        ->and($context['binding_count'])->toBe(2)
        ->and($context['time_ms'])->toBe(750.5)
        ->and($context['connection'])->toBe(DB::connection()->getName());
});

it('never puts a binding value in the log', function (): void {
    $written = [];
    slow_query_channel($written);

    (new SlowQueryLogger)->handle(slow_query_event('select * from users where email = ? and card = ?', ['secret@example.test', '4111111111111111']));

    $serialized = json_encode($written, JSON_THROW_ON_ERROR);

    expect($written)->toHaveCount(1)
        ->and($serialized)->not->toContain('secret@example.test')
        ->and($serialized)->not->toContain('4111111111111111');
});

it('ignores a query at or under the threshold and logs one over it', function (): void {
    $written = [];
    slow_query_channel($written);
    $logger = new SlowQueryLogger;

    $logger->handle(slow_query_event(time: 499.0));
    $logger->handle(slow_query_event(time: 500.0));

    expect($written)->toBe([]);

    $logger->handle(slow_query_event(time: 500.1));

    expect($written)->toHaveCount(1);
});

it('names the route for an http request and the command for a console one', function (): void {
    $written = [];
    slow_query_channel($written);
    $logger = new SlowQueryLogger;

    $_SERVER['argv'] = ['artisan', 'queue:work', '--once'];
    $logger->handle(slow_query_event());

    $route = new Illuminate\Routing\Route('GET', '/slow', fn (): string => 'ok');
    $route->name('slow.example');
    $request = Illuminate\Http\Request::create('/slow');
    $request->setRouteResolver(static fn (): Illuminate\Routing\Route => $route);
    app()->instance('request', $request);
    $logger->handle(slow_query_event());

    expect($written[0][1]['origin'])->toBe('queue:work')
        ->and($written[1][1]['origin'])->toBe('slow.example');
});

it('gives one fingerprint to one query shape and another to a different one', function (): void {
    $written = [];
    slow_query_channel($written);
    $logger = new SlowQueryLogger;

    $logger->handle(slow_query_event("select * from users where id in (?, ?) and name = 'a'", [1, 2]));
    $logger->handle(slow_query_event("SELECT  *  FROM users\n WHERE id IN (?) and name = 'bb'", [3]));
    $logger->handle(slow_query_event('select * from users where id in (?, ?, ?, ?) and name = 42', [1, 2, 3, 4]));
    $logger->handle(slow_query_event('select * from posts where id in (?)', [1]));

    [$first, $second, $third, $other] = array_map(static fn (array $entry): string => $entry[1]['fingerprint'], $written);

    expect($first)->toMatch('/^[0-9a-f]{16}$/')
        ->and($second)->toBe($first)
        ->and($third)->toBe($first)
        ->and($other)->not->toBe($first)
        ->and($first)->not->toContain('users');
});

it('swallows a failing channel and reports it once', function (): void {
    $channel = Mockery::mock(LoggerInterface::class);
    $channel->shouldReceive('warning')->andThrow(new RuntimeException('disk full'));
    Log::shouldReceive('channel')->with('slow_queries')->andReturn($channel);

    $handler = Mockery::mock(ExceptionHandler::class);
    $handler->shouldReceive('report')->once();
    app()->instance(ExceptionHandler::class, $handler);

    $logger = new SlowQueryLogger;
    $logger->handle(slow_query_event());
    $logger->handle(slow_query_event());

    expect(true)->toBeTrue();
});

it('does not log the queries its own write issues', function (): void {
    $logger = new SlowQueryLogger;
    $calls = 0;
    $channel = Mockery::mock(LoggerInterface::class);
    $channel->shouldReceive('warning')->andReturnUsing(function () use (&$calls, $logger): void {
        $calls++;
        $logger->handle(slow_query_event());
    });
    Log::shouldReceive('channel')->with('slow_queries')->andReturn($channel);

    $logger->handle(slow_query_event());

    expect($calls)->toBe(1);
});
