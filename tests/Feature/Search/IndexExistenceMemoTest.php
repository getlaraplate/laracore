<?php

declare(strict_types=1);

use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Laraplate\Core\Cache\CacheManager;
use Laraplate\Core\Search\Support\IndexExistenceMemo;
use Laraplate\Core\Tests\Stubs\Search\IndexCheckCountingEngineStub;
use Laraplate\Core\Tests\Stubs\Search\IndexMemoSearchableStubModel;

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

    IndexExistenceMemo::forget('core_index_memo_stub');
    index_memo_save($engine);

    expect($engine->check_calls)->toBe(2);
});

it('remembers an index in cache across a cleared static state until the flush', function (): void {
    IndexExistenceMemo::remember('core_memo_index');

    expect(IndexExistenceMemo::known('core_memo_index'))->toBeTrue()
        ->and(IndexExistenceMemo::known('core_other_index'))->toBeFalse();

    IndexExistenceMemo::forget('core_memo_index');

    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();
});

it('answers from the shared cache once the static state is cleared', function (): void {
    IndexExistenceMemo::remember('core_memo_index');
    IndexExistenceMemo::flush();

    expect(IndexExistenceMemo::known('core_memo_index'))->toBeTrue();
});

it('stops trusting an index that another process forgot', function (): void {
    IndexExistenceMemo::remember('core_memo_index');

    // Another process deletes the index: it drops the shared entry, not this process's static one.
    Cache::forget(CacheManager::key('search', 'index_exists', 'core_memo_index'));
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeTrue();

    // The next queued job clears the static copy, then the shared cache says unknown.
    IndexExistenceMemo::flush();
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();
});

it('forgets one index from the static state and the shared cache', function (): void {
    IndexExistenceMemo::remember('core_memo_index');
    IndexExistenceMemo::forget('core_memo_index');
    IndexExistenceMemo::flush();

    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();
});

it('degrades to unknown when the cache store throws, keeping a static-only memo', function (): void {
    Cache::shouldReceive('get', 'put', 'forget')->andThrow(new RuntimeException('cache down'));

    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();

    IndexExistenceMemo::remember('core_memo_index');
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeTrue();

    IndexExistenceMemo::forget('core_memo_index');
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();
});

it('flushes the memo before a queued job but not a sync one', function (): void {
    $job = Mockery::mock(Illuminate\Contracts\Queue\Job::class);
    $listener = new Laraplate\Core\Listeners\FlushIndexExistenceBeforeJob;

    IndexExistenceMemo::remember('core_memo_index');
    Cache::forget(CacheManager::key('search', 'index_exists', 'core_memo_index'));
    $listener->handle(new JobProcessing('sync', $job));
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeTrue();

    $listener->handle(new JobProcessing('redis', $job));
    expect(IndexExistenceMemo::known('core_memo_index'))->toBeFalse();
});

it('ensures the index of a model of another class than the caller', function (): void {
    $engine = new IndexCheckCountingEngineStub;
    $other = (new IndexMemoSearchableStubModel)->withEngine($engine)->forceFill(['id' => 1]);
    $caller = (new Laraplate\Core\Tests\Stubs\Search\BulkSearchableStubModel)
        ->withEngine(new Laraplate\Core\Tests\Stubs\Search\RecordingSearchEngineStub);

    $caller->queueMakeSearchable(collect([$other]));

    expect($engine->check_calls)->toBe(1);
});
