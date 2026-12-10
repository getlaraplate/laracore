<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

/**
 * @return list<Event>
 */
function scheduledEventsFor(string $command): array
{
    return array_values(array_filter(
        resolve(Schedule::class)->events(),
        static fn (Event $event): bool => str_contains((string) $event->command, $command),
    ));
}

it('schedules each maintenance command on one server only', function (string $command, string $expression, ?string $option): void {
    $events = scheduledEventsFor($command);

    expect($events)->toHaveCount(1)
        ->and($events[0]->onOneServer)->toBeTrue()
        ->and($events[0]->expression)->toBe($expression);

    if ($option !== null) {
        expect((string) $events[0]->command)->toContain($option);
    }
})->with([
    'failed jobs' => ['queue:prune-failed', '0 0 * * *', '--hours=168'],
    'job batches' => ['queue:prune-batches', '0 0 * * *', '--hours=48'],
    'sanctum tokens' => ['sanctum:prune-expired', '0 0 * * *', '--hours=24'],
    'horizon metrics' => ['horizon:snapshot', '*/5 * * * *', null],
    'notifications' => ['notifications:prune', '0 0 * * *', null],
]);

it('falls back to the database cache store when redis is down', function (): void {
    expect(config('cache.stores.failover.stores'))->toBe(['redis', 'database']);
});
