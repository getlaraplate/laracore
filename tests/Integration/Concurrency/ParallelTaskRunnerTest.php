<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Concurrency\BatchOutcome;
use Laraplate\Core\Concurrency\BatchSummary;
use Laraplate\Core\Concurrency\BatchTask;
use Laraplate\Core\Concurrency\Contracts\BatchReporter;
use Laraplate\Core\Concurrency\ErrorPolicy;
use Laraplate\Core\Concurrency\Exceptions\BatchExecutionFailedException;
use Laraplate\Core\Concurrency\ParallelTaskRunner;

beforeEach(function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('pcntl extension not available; ParallelTaskRunner needs forks.');
    }

    if (! Container::getInstance()->bound('log')) {
        Container::getInstance()->singleton('log', static fn () => new class
        {
            public function info(): void {}

            public function warning(): void {}

            public function error(): void {}

            public function debug(): void {}

            public function notice(): void {}

            public function critical(): void {}

            public function alert(): void {}

            public function emergency(): void {}

            public function log(): void {}
        });
    }
});

it('returns an empty summary when no tasks are given', function (): void {
    $summary = ParallelTaskRunner::make()->run([]);

    expect($summary)->toBeInstanceOf(BatchSummary::class);
    expect($summary->totalTasks)->toBe(0);
    expect($summary->hasFailures())->toBeFalse();
});

it('runs a single task in a child process and reports its output back to the parent', function (): void {
    $tasks = [
        new BatchTask(id: 'only', units: 7, run: fn (): int => 42),
    ];

    $summary = ParallelTaskRunner::make()
        ->concurrent(1)
        ->keepResults(true)
        ->run($tasks);

    expect($summary->totalTasks)->toBe(1);
    expect($summary->totalUnitsProcessed)->toBe(7);
    expect($summary->successCount())->toBe(1);
    expect($summary->outcomes[0]->output)->toBe(42);
});

it('runs multiple tasks with a worker pool and accumulates units', function (): void {
    $tasks = [];

    for ($i = 0; $i < 6; $i++) {
        $tasks[] = new BatchTask(
            id: "task_{$i}",
            units: 10,
            run: function (): int {
                usleep(50_000);

                return 1;
            },
        );
    }

    $summary = ParallelTaskRunner::make()
        ->concurrent(3)
        ->run($tasks);

    expect($summary->totalTasks)->toBe(6);
    expect($summary->totalUnitsProcessed)->toBe(60);
    expect($summary->hasFailures())->toBeFalse();
});

it('throws BatchExecutionFailedException on FailFast', function (): void {
    $tasks = [
        new BatchTask(id: 'ok', units: 5, run: fn (): int => 1),
        new BatchTask(id: 'boom', units: 5, run: function (): never {
            throw new RuntimeException('intentional');
        }),
    ];

    $caught = null;

    try {
        ParallelTaskRunner::make()
            ->concurrent(1)
            ->errorPolicy(ErrorPolicy::FailFast)
            ->run($tasks);
    } catch (Throwable $e) {
        $caught = $e;
    }

    expect($caught)->toBeInstanceOf(BatchExecutionFailedException::class);
    expect($caught->outcome->taskId)->toBe('boom');
    expect($caught->outcome->error['message'] ?? null)->toBe('intentional');
});

it('continues on failures and collects them when policy is ContinueOnError', function (): void {
    $tasks = [
        new BatchTask(id: 'ok', units: 5, run: fn (): int => 1),
        new BatchTask(id: 'fail', units: 5, run: function (): never {
            throw new RuntimeException('intentional');
        }),
        new BatchTask(id: 'ok2', units: 5, run: fn (): int => 1),
    ];

    $summary = ParallelTaskRunner::make()
        ->concurrent(1)
        ->errorPolicy(ErrorPolicy::ContinueOnError)
        ->run($tasks);

    expect($summary->totalTasks)->toBe(3);
    expect($summary->successCount())->toBe(2);
    expect($summary->failureCount())->toBe(1);
    expect($summary->failures[0]->taskId)->toBe('fail');
    expect($summary->totalUnitsProcessed)->toBe(10);
});

it('rejects items that are not BatchTask instances', function (): void {
    expect(fn () => ParallelTaskRunner::make()->run(['not a task']))
        ->toThrow(InvalidArgumentException::class);
});

it('invokes the reporter for start, progress and finish', function (): void {
    $reporter = new class implements BatchReporter
    {
        /**
         * @var list<array{event: string, payload: mixed}>
         */
        public array $events = [];

        public function start(int $totalTasks, int $totalUnits): void
        {
            $this->events[] = ['event' => 'start', 'payload' => ['tasks' => $totalTasks, 'units' => $totalUnits]];
        }

        public function progress(BatchOutcome $outcome): void
        {
            $this->events[] = ['event' => 'progress', 'payload' => $outcome->taskId];
        }

        public function failure(BatchOutcome $outcome): void
        {
            $this->events[] = ['event' => 'failure', 'payload' => $outcome->taskId];
        }

        public function finish(BatchSummary $summary): void
        {
            $this->events[] = ['event' => 'finish', 'payload' => $summary->totalTasks];
        }
    };

    ParallelTaskRunner::make()
        ->concurrent(1)
        ->reportTo($reporter)
        ->run([
            new BatchTask(id: 'a', units: 1, run: fn (): int => 1),
            new BatchTask(id: 'b', units: 1, run: fn (): int => 2),
        ]);

    $event_names = array_column($reporter->events, 'event');

    expect($event_names[0])->toBe('start');
    expect(end($event_names))->toBe('finish');
    expect(array_count_values($event_names)['progress'] ?? 0)->toBe(2);
});

it('sums queryCount from each forked child into BatchSummary::totalQueryCount', function (): void {
    $tasks = [
        new BatchTask(id: 'sql_light', units: 1, run: function (): bool {
            DB::connection((string) config('database.default'))->select('select 1');

            return true;
        }),
        new BatchTask(id: 'sql_heavy', units: 1, run: function (): bool {
            $connection = DB::connection((string) config('database.default'));
            $connection->select('select 1');
            $connection->select('select 1');

            return true;
        }),
    ];

    $summary = ParallelTaskRunner::make()
        ->concurrent(1)
        ->keepResults(true)
        ->run($tasks);

    expect($summary->totalQueryCount)->toBeGreaterThanOrEqual(3);
    expect($summary->outcomes[0]->queryCount + $summary->outcomes[1]->queryCount)->toBe($summary->totalQueryCount);
});

it('tracks queries on the database manager runtime default connection', function (): void {
    config()->set('database.connections.parallel_runtime_default', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);
    DB::purge('parallel_runtime_default');
    $runtime_connection = DB::connection('parallel_runtime_default');
    $database_manager = DB::getFacadeRoot();
    $runtime_manager = Mockery::mock();
    $runtime_manager->shouldReceive('getDefaultConnection')->andReturn('parallel_runtime_default');
    $runtime_manager->shouldReceive('connection')
        ->with('parallel_runtime_default')
        ->andReturn($runtime_connection);
    DB::swap($runtime_manager);

    $runner = ParallelTaskRunner::make();
    $execute = new ReflectionMethod($runner, 'executeTask');
    $execute->setAccessible(true);

    try {
        $outcome = $execute->invoke($runner, new BatchTask(
            id: 'runtime-default',
            units: 1,
            run: fn (): array => $runtime_connection->select('select 1'),
        ));

        expect($outcome->queryCount)->toBe(1);
    } finally {
        DB::swap($database_manager);
        DB::disconnect('parallel_runtime_default');
        DB::purge('parallel_runtime_default');
    }
});
