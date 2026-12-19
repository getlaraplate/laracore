<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Concurrency\Sizing\ResourceSizer;

it('keeps requested parallelism when CPU permits and no DB is queried', function (): void {
    $sizer = ResourceSizer::compute(requestedParallel: 1, batchSize: 100);

    expect($sizer->requestedParallel)->toBe(1);
    expect($sizer->cpuParallel)->toBeGreaterThanOrEqual(1);
    expect($sizer->effectiveParallel)->toBeGreaterThanOrEqual(1);
    expect($sizer->originalBatchSize)->toBe(100);
    expect($sizer->effectiveBatchSize)->toBe(100);
});

it('caps parallelism by CPU cores when requested is too high', function (): void {
    $high = ResourceSizer::detectCpuCores() + 100;

    $sizer = ResourceSizer::compute(requestedParallel: $high, batchSize: 200);

    expect($sizer->requestedParallel)->toBe($high);
    expect($sizer->cpuParallel)->toBeLessThan($high);
    expect($sizer->effectiveParallel)->toBe($sizer->cpuParallel);
    expect($sizer->effectiveBatchSize)->toBeLessThan(200);
    expect($sizer->warnings)->not->toBeEmpty();
});

it('clamps the minimum batch size', function (): void {
    $high = ResourceSizer::detectCpuCores() + 1000;

    $sizer = ResourceSizer::compute(requestedParallel: $high, batchSize: 5);

    expect($sizer->effectiveBatchSize)->toBeGreaterThanOrEqual(10);
});

it('caps parallelism by the free Oracle sessions', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('oracle');
    // OCI8 returns upper-case column names unless told otherwise.
    $connection->shouldReceive('selectOne')->once()->andReturn((object) ['LIMIT_VALUE' => '  5', 'CURRENT_UTILIZATION' => 4]);
    DB::shouldReceive('connection')->with('oracle_sizing')->andReturn($connection);

    $sizer = ResourceSizer::compute(requestedParallel: ResourceSizer::detectCpuCores() + 10, batchSize: 100, connection: 'oracle_sizing');

    expect($sizer->dbParallel)->toBe(1);
});

it('keeps the CPU cap when Oracle sessions are unlimited', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->andReturn('oracle');
    $connection->shouldReceive('selectOne')->once()->andReturn((object) ['limit_value' => 'UNLIMITED', 'current_utilization' => 40]);
    DB::shouldReceive('connection')->with('oracle_sizing')->andReturn($connection);

    $sizer = ResourceSizer::compute(requestedParallel: ResourceSizer::detectCpuCores() + 10, batchSize: 100, connection: 'oracle_sizing');

    expect($sizer->dbParallel)->toBe($sizer->cpuParallel);
});

it('detects at least one CPU core', function (): void {
    expect(ResourceSizer::detectCpuCores())->toBeGreaterThanOrEqual(1);
});
