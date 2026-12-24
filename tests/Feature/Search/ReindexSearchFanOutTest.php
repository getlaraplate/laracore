<?php

declare(strict_types=1);

use Illuminate\Bus\PendingBatch;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Search\Jobs\ReindexSearchJob;
use Laraplate\Core\Search\Jobs\ReindexSearchRangeJob;
use Laraplate\Core\Tests\Stubs\Search\ReindexFanOutStubModel;

beforeEach(function (): void {
    ReindexFanOutStubModel::$indexed = [];
    config(['scout.chunk.searchable' => 500]);

    Schema::create('core_test_reindex_fan_out_stub', function (Blueprint $table): void {
        $table->id();
    });

    foreach (array_chunk(range(1, 1250), 500) as $ids) {
        ReindexFanOutStubModel::query()->insert(array_map(static fn (int $id): array => ['id' => $id], $ids));
    }
});

it('fans a bulk reindex out into one batch of key-range jobs covering every key once', function (): void {
    Bus::fake();

    (new ReindexSearchJob(ReindexFanOutStubModel::class))->handle();

    Bus::assertBatched(function (PendingBatch $batch): bool {
        $ranges = $batch->jobs->map(static fn (ReindexSearchRangeJob $job): array => [$job->fromKey, $job->toKey])->all();

        return $batch->name === 'reindex:' . ReindexFanOutStubModel::class
            && $ranges === [[1, 500], [501, 1000], [1001, 1250]];
    });
    Bus::assertBatchCount(1);
});

it('indexes only the rows of its own range with a single between query', function (): void {
    DB::enableQueryLog();

    (new ReindexSearchRangeJob(ReindexFanOutStubModel::class, 501, 1000))->handle();

    $selects = collect(DB::getQueryLog())->pluck('query')->filter(static fn (string $sql): bool => str_starts_with($sql, 'select'));

    expect(ReindexFanOutStubModel::$indexed)->toBe(range(501, 1000))
        ->and($selects)->toHaveCount(1)
        ->and($selects->first())->toContain('between');
});

it('resumes the chain after the batch with connection, queue and catch callbacks preserved', function (): void {
    Bus::fake();

    $job = new ReindexSearchJob(ReindexFanOutStubModel::class);
    $job->chainConnection = 'redis';
    $job->chainQueue = 'indexing';
    $job->chainCatchCallbacks = [static fn (): bool => true];
    $job->chain([new ReindexSearchJob(ReindexFanOutStubModel::class), new ReindexSearchJob(ReindexFanOutStubModel::class)]);
    $job->handle();

    expect($job->chained)->toBe([]);

    $callback = null;
    Bus::assertBatched(function (PendingBatch $batch) use (&$callback): bool {
        $callback = $batch->thenCallbacks()[0] ?? null;

        return $callback !== null;
    });

    $callback(null);

    Bus::assertDispatched(ReindexSearchJob::class, static fn (ReindexSearchJob $next): bool => count($next->chained) === 1
        && $next->connection === 'redis'
        && $next->queue === 'indexing'
        && $next->chainConnection === 'redis'
        && $next->chainQueue === 'indexing'
        && count($next->chainCatchCallbacks) === 1);
});

it('pins the batch to the job connection', function (): void {
    Bus::fake();

    $job = new ReindexSearchJob(ReindexFanOutStubModel::class);
    $job->onConnection('redis');
    $job->handle();

    Bus::assertBatched(static fn (PendingBatch $batch): bool => $batch->connection() === 'redis');
});
