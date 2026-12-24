<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Tests\Stubs\Database\MillisecondMomentStubModel;
use Laraplate\Core\Tests\Stubs\Database\MomentStubModel;

/*
 * A dateTime($column, 3) keeps milliseconds on every engine, and the other date columns read as before. On Oracle the
 * column is a TIMESTAMP(3) and the session prints three fraction digits for every TIMESTAMP (Core's
 * OracleConnectionResolver). The engines group runs this on every engine.
 */

uses()->group('engines');

beforeEach(function (): void {
    Schema::dropIfExists(MomentStubModel::TABLE);
    Schema::create(MomentStubModel::TABLE, static function (Blueprint $table): void {
        $table->id();
        $table->dateTime('at_ms', 3)->nullable();
        $table->dateTime('at')->nullable();
        $table->date('day')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
});

afterEach(function (): void {
    Carbon::setTestNow();
    Schema::dropIfExists(MomentStubModel::TABLE);
});

it('stores and reads a millisecond moment', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-01-02 10:11:12.567'));

    $moment = MillisecondMomentStubModel::query()->create(['at_ms' => Carbon::parse('2026-01-02 10:11:12.345')]);
    $read = MillisecondMomentStubModel::query()->findOrFail($moment->getKey());

    expect($read->at_ms?->format('Y-m-d H:i:s.v'))->toBe('2026-01-02 10:11:12.345')
        ->and(MillisecondMomentStubModel::query()->where('at_ms', '2026-01-02 10:11:12.345')->exists())->toBeTrue()
        ->and(MillisecondMomentStubModel::query()->where('at_ms', '>', '2026-01-02 10:11:12.344')->where('at_ms', '<', '2026-01-02 10:11:12.346')->count())->toBe(1);
});

it('reads the whole second columns as before', function (): void {
    // Whole seconds: SQL Server keeps a fraction in the DATETIME of timestamps(), the other engines round it.
    Carbon::setTestNow(Carbon::parse('2026-01-02 10:11:12'));

    $moment = MomentStubModel::query()->create(['at' => Carbon::parse('2026-01-03 04:05:06'), 'day' => Carbon::parse('2026-01-04')]);
    $moment->delete();
    $read = MomentStubModel::withTrashed()->findOrFail($moment->getKey());

    expect($read->at?->format('Y-m-d H:i:s.v'))->toBe('2026-01-03 04:05:06.000')
        ->and($read->day?->format('Y-m-d H:i:s'))->toBe('2026-01-04 00:00:00')
        ->and($read->created_at?->format('Y-m-d H:i:s.v'))->toBe('2026-01-02 10:11:12.000')
        ->and($read->updated_at?->format('Y-m-d H:i:s.v'))->toBe('2026-01-02 10:11:12.000')
        ->and($read->deleted_at?->format('Y-m-d H:i:s.v'))->toBe('2026-01-02 10:11:12.000')
        ->and(MomentStubModel::query()->whereKey($moment->getKey())->exists())->toBeFalse()
        ->and(MomentStubModel::withTrashed()->where('created_at', Carbon::parse('2026-01-02 10:11:12'))->exists())->toBeTrue()
        ->and(MomentStubModel::withTrashed()->whereDate('day', '2026-01-04')->exists())->toBeTrue();
});

it('declares the columns and prints the values Oracle reads back', function (): void {
    if (DB::connection()->getDriverName() !== 'oracle') {
        $this->markTestSkipped('The session date formats and the column types checked here are Oracle\'s.');
    }

    DB::table(MomentStubModel::TABLE)->insert([
        'at_ms' => '2026-01-02 10:11:12.345',
        'at' => '2026-01-02 10:11:12',
        'day' => '2026-01-02',
        'created_at' => '2026-01-02 10:11:12',
        'deleted_at' => '2026-01-02 10:11:12.567',
    ]);

    $types = collect(DB::select('select column_name, data_type from user_tab_columns where table_name = ?', [mb_strtoupper(MomentStubModel::TABLE)]))
        ->mapWithKeys(static fn (object $column): array => [mb_strtolower((string) $column->column_name) => (string) $column->data_type])
        ->only(['at_ms', 'at', 'day', 'created_at', 'deleted_at'])
        ->sortKeys()
        ->all();
    $row = (array) DB::table(MomentStubModel::TABLE)->select(['at_ms', 'at', 'day', 'created_at', 'deleted_at'])->first();

    expect($types)->toBe(['at' => 'DATE', 'at_ms' => 'TIMESTAMP(3)', 'created_at' => 'TIMESTAMP(0)', 'day' => 'DATE', 'deleted_at' => 'TIMESTAMP(0)'])
        ->and($row)->toBe([
            'at_ms' => '2026-01-02 10:11:12.345',
            'at' => '2026-01-02 10:11:12',
            'day' => '2026-01-02 00:00:00',
            // A TIMESTAMP(0) prints three zero digits; a fraction written to it is rounded, as on MySQL and
            // PostgreSQL. SQL Server's datetime keeps it, SQLite keeps the text.
            'created_at' => '2026-01-02 10:11:12.000',
            'deleted_at' => '2026-01-02 10:11:13.000',
        ]);
});
