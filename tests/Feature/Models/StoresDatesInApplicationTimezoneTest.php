<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Tests\Stubs\Models\DatedRecordStub;

/*
 * A date cast stores the calendar date alone, on every driver: a DATE column on Db2 for LUW refuses a bound value that
 * carries a time (CLI0114E). A datetime cast keeps the time, converted to the application timezone.
 */

beforeEach(function (): void {
    Schema::create('dated_records', function (Blueprint $table): void {
        $table->id();
        $table->date('released_on')->nullable();
        $table->date('opened_on')->nullable();
        $table->dateTime('happened_at')->nullable();
    });
});

/**
 * @return array<string, mixed>
 */
function dated_record_row(int $id): array
{
    return (array) DB::table('dated_records')->where('id', $id)->first(['released_on', 'opened_on', 'happened_at']);
}

it('stores a date cast as the date alone when it is given a moment with a time', function (): void {
    $record = DatedRecordStub::query()->create([
        'released_on' => Carbon::parse('2026-04-04 10:34:24'),
        'opened_on' => CarbonImmutable::parse('2026-04-05 23:59:59'),
        'happened_at' => Carbon::parse('2026-04-06 08:15:00'),
    ]);

    expect(dated_record_row($record->id))->toBe([
        'released_on' => '2026-04-04',
        'opened_on' => '2026-04-05',
        'happened_at' => '2026-04-06 08:15:00',
    ]);
});

it('stores a date cast as the date alone when it is given a string with a time', function (): void {
    $record = DatedRecordStub::query()->create(['released_on' => '2026-04-04 10:34:24', 'opened_on' => '2026-04-05']);

    expect(dated_record_row($record->id))->toMatchArray(['released_on' => '2026-04-04', 'opened_on' => '2026-04-05']);
});

it('keeps the calendar date of a moment built in another timezone', function (): void {
    $record = DatedRecordStub::query()->create([
        'released_on' => Carbon::parse('2026-04-04 00:30:00', 'Europe/Rome'),
        'happened_at' => Carbon::parse('2026-04-04 00:30:00', 'Europe/Rome'),
    ]);

    expect(dated_record_row($record->id))->toMatchArray([
        'released_on' => '2026-04-04',
        'happened_at' => '2026-04-03 22:30:00',
    ]);
});

it('reads a stored date back as a date and leaves a null date null', function (): void {
    $record = DatedRecordStub::query()->create(['released_on' => '2026-04-04 10:34:24', 'opened_on' => null]);
    $fresh = DatedRecordStub::query()->findOrFail($record->id);

    expect($fresh->released_on->toDateTimeString())->toBe('2026-04-04 00:00:00')
        ->and($fresh->opened_on)->toBeNull()
        ->and($fresh->isDirty())->toBeFalse();
});
