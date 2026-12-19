<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Jobs;

use Illuminate\Bus\Batchable;
use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISearchableModel;

/**
 * Reindexes the rows of one searchable model whose scout key lies in a closed
 * range. {@see ReindexSearchJob} fans a table out into these so no single job
 * has to walk the whole table under the queue timeout.
 */
final class ReindexSearchRangeJob extends CommonSearchJob
{
    use Batchable;

    /**
     * @param  class-string<Model&ISearchableModel>  $modelClass
     */
    public function __construct(
        public readonly string $modelClass,
        public readonly int|string $fromKey,
        public readonly int|string $toKey,
    ) {
        parent::__construct();
    }

    public function handle(): void
    {
        if ($this->batch()?->cancelled()) {
            return;
        }

        $model = new $this->modelClass;

        $models = $this->modelClass::makeAllSearchableQuery()
            ->whereBetween($model->qualifyColumn($model->getScoutKeyName()), [$this->fromKey, $this->toKey])
            ->get()
            ->filter(static fn (Model $candidate): bool => $candidate->shouldBeSearchable());

        if ($models->isEmpty()) {
            return;
        }

        $model->queueMakeSearchable($models);
    }
}
