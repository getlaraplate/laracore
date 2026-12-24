<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Jobs;

use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Laraplate\Core\Contracts\ISearchableModel;
use Laravel\Scout\Searchable;

/**
 * Job for reindexing all models of a specified class
 * Supports both Elasticsearch and Typesense.
 */
final class ReindexSearchJob extends CommonSearchJob
{
    /**
     * Constructor.
     *
     * @param  string  $model_class  Class name of models to reindex
     * @param  bool  $use_bulk  Whether to use bulk indexing
     * @param  int  $batch_size  Number of records to process in each batch (for bulk)
     */
    public function __construct(private readonly string $model_class, private readonly bool $use_bulk = true, private readonly int $batch_size = 500)
    {
        parent::__construct();
    }

    /**
     * Mirrors {@see \Illuminate\Bus\Queueable::dispatchNextJobInChain()}, which
     * can no longer run from the finished job: it keeps the chain's connection,
     * queue and catch callbacks on the next job.
     *
     * @param  list<string>  $chained
     * @param  array<array-key, mixed>|null  $chain_catch_callbacks
     */
    public static function dispatchChainedJob(array $chained, ?string $chain_connection, ?string $chain_queue, ?array $chain_catch_callbacks): void
    {
        dispatch(tap(unserialize(array_shift($chained)), static function (object $next) use ($chained, $chain_connection, $chain_queue, $chain_catch_callbacks): void {
            $next->chained = $chained;

            $next->onConnection($next->connection ?: $chain_connection);
            $next->onQueue($next->queue ?: $chain_queue);

            $next->chainConnection = $chain_connection;
            $next->chainQueue = $chain_queue;
            $next->chainCatchCallbacks = $chain_catch_callbacks;
        }));
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        if (! $this->isModelClassValid()) {
            $this->logModelClassError();

            return;
        }

        $model_instance = new $this->model_class();

        if (! $this->isModelSearchable() || ! $model_instance instanceof ISearchableModel) {
            $this->logModelNotSearchableError();

            return;
        }

        $driver = config('scout.driver');
        $index_name = $model_instance->searchableAs();

        $this->logReindexStart($driver, $index_name);

        try {
            if ($this->use_bulk) {
                $this->bulkReindex($model_instance, $index_name);
            } else {
                $this->individualReindex($model_instance);
            }
        } catch (Exception $exception) {
            $this->handleReindexException($exception, $driver);
        }
    }

    private function isModelClassValid(): bool
    {
        return class_exists($this->model_class);
    }

    private function logModelClassError(): void
    {
        Log::error(sprintf('Reindex job failed: Model class %s does not exist', $this->model_class));
    }

    private function isModelSearchable(): bool
    {
        return in_array(Searchable::class, class_uses_recursive($this->model_class), true);
    }

    private function logModelNotSearchableError(): void
    {
        Log::error(sprintf('Reindex job failed: Model class %s does not use the Searchable trait', $this->model_class));
    }

    private function logReindexStart(string $driver, string $index_name): void
    {
        Log::info(sprintf('Starting reindex job for %s with %s driver', $this->model_class, $driver), [
            'model' => $this->model_class,
            'index' => $index_name,
            'use_bulk' => $this->use_bulk,
            'batch_size' => $this->batch_size,
        ]);
    }

    /**
     * Scans the models the way `scout:import` does, through `makeAllSearchableUsing`,
     * so rows that a global scope such as `LocaleScope` hides from `query()` (e.g.
     * content with no translation in the current locale) are still reindexed.
     */
    private function bulkReindex(ISearchableModel $model_instance, string $index_name): void
    {
        $chunk = (int) config('scout.chunk.searchable', 500);
        $ranges = $this->keyRanges($model_instance, $chunk);

        if ($ranges === []) {
            Log::info('Bulk reindex job found nothing to index', [
                'model' => $this->model_class,
                'index' => $index_name,
            ]);

            return;
        }

        $jobs = array_map(
            fn (array $range): ReindexSearchRangeJob => new ReindexSearchRangeJob($this->model_class, $range[0], $range[1]),
            $ranges,
        );

        $pending = Bus::batch($jobs)
            ->name('reindex:' . $this->model_class)
            ->onQueue(config('scout.queue.queue', 'indexing'));

        if ($this->connection !== null) {
            $pending->onConnection($this->connection);
        }

        // The jobs chained after this one (CheckIndexCommand) must wait for every
        // range, so the chain is taken off this job and resumed by the batch.
        $chained = $this->chained;

        if ($chained !== []) {
            $chain_connection = $this->chainConnection;
            $chain_queue = $this->chainQueue;
            $chain_catch_callbacks = $this->chainCatchCallbacks;
            $this->chained = [];

            $pending->then(static function () use ($chained, $chain_connection, $chain_queue, $chain_catch_callbacks): void {
                self::dispatchChainedJob($chained, $chain_connection, $chain_queue, $chain_catch_callbacks);
            });
        }

        $pending->dispatch();

        Log::info('Bulk reindex job fanned out into key ranges', [
            'model' => $this->model_class,
            'index' => $index_name,
            'ranges' => count($ranges),
        ]);
    }

    /**
     * Walks only the key column, one chunk at a time, so the table is never loaded.
     * Boundary keys work for integer, UUID and ULID keys alike.
     *
     * @return list<array{0: int|string, 1: int|string}>
     */
    private function keyRanges(ISearchableModel $model_instance, int $chunk): array
    {
        $key = $model_instance->getScoutKeyName();
        $ranges = [];

        $model_instance::makeAllSearchableQuery()
            ->select($model_instance->qualifyColumn($key))
            ->chunkById($chunk, static function (iterable $rows) use ($key, &$ranges): void {
                $keys = collect($rows)->map(static fn (Model $row): int|string => $row->getAttribute($key));
                $ranges[] = [$keys->first(), $keys->last()];
            }, $model_instance->qualifyColumn($key), $key);

        return $ranges;
    }

    private function individualReindex(ISearchableModel $model_instance): void
    {
        $count = 0;
        $model_instance::makeAllSearchableQuery()->chunk($this->batch_size, function (iterable $models) use (&$count): void {
            foreach ($models as $model) {
                $model->searchable();
                $count++;
            }
        });

        Log::info('Individual reindex job completed successfully', [
            'model' => $this->model_class,
            'count' => $count,
        ]);
    }

    private function handleReindexException(Exception $e, string $driver): void
    {
        Log::error('Error during reindex job', [
            'model' => $this->model_class,
            'driver' => $driver,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);

        if ($this->tries > $this->attempts()) {
            $this->release($this->backoff[$this->attempts() - 1] ?? 60);

            return;
        }

        $this->fail($e);
    }
}
