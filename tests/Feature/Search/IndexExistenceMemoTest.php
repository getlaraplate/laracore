<?php

declare(strict_types=1);

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Modules\Core\Search\Support\IndexExistenceMemo;
use Modules\Core\Tests\Stubs\Search\IndexCheckCountingEngineStub;
use Modules\Core\Tests\Stubs\Search\IndexMemoSearchableStubModel;

beforeEach(function (): void {
    config(['scout.queue' => true]);
    Event::fake();
    IndexExistenceMemo::flush();
});

afterEach(function (): void {
    IndexExistenceMemo::flush();
});

function index_memo_save(IndexCheckCountingEngineStub $engine): void
{
    $model = (new IndexMemoSearchableStubModel)->withEngine($engine)->forceFill(['id' => 1]);
    $model->queueMakeSearchable(collect([$model]));
}

it('checks the index once for repeated saves and again after a flush', function (): void {
    $engine = new IndexCheckCountingEngineStub;

    index_memo_save($engine);
    index_memo_save($engine);

    expect($engine->check_calls)->toBe(1);

    IndexExistenceMemo::flush();
    index_memo_save($engine);

    expect($engine->check_calls)->toBe(2);
});

it('remembers an index in cache across a cleared static state until the flush', function (): void {
    IndexExistenceMemo::remember('core_memo_index');

    expect(IndexExistenceMemo::known('core_memo_index'))->toBeTrue()
        ->and(IndexExistenceMemo::known('core_other_index'))->toBeFalse();

    IndexExistenceMemo::flush();

    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();
});

it('flushes the memo before a queued job but not a sync one', function (): void {
    $job = Mockery::mock(Illuminate\Contracts\Queue\Job::class);
    $listener = new Modules\Core\Listeners\FlushIndexExistenceBeforeJob;

    IndexExistenceMemo::remember('core_memo_index');
    $listener->handle(new JobProcessing('sync', $job));
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeTrue();

    $listener->handle(new JobProcessing('redis', $job));
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();
});
