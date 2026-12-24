<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\AddedColumns;
use Laraplate\Core\Enums\CoreTables;

/*
 * A Laraplate migration claims the columns it adds to a table it shares with the application, before it adds them,
 * so that its rollback drops those and keeps the application's.
 */

beforeEach(function (): void {
    Schema::dropIfExists('added_columns_scratch');
    Schema::create('added_columns_scratch', static function (Blueprint $table): void {
        $table->id();
        $table->string('kept');
    });
    Schema::dropIfExists(CoreTables::AddedColumns->value);
});

function added_columns(): AddedColumns
{
    /** @var Connection $connection */
    $connection = app('db')->connection();

    return new AddedColumns($connection);
}

it('claims only the columns the table does not have yet, and keeps the claims of earlier runs', function (): void {
    expect(added_columns()->claimed('added_columns_scratch'))->toBeNull();

    $first = added_columns()->claim('added_columns_scratch', ['kept', 'Added']);

    // The interrupted run added its column; the rerun finds it, still claimed, and claims the next one.
    Schema::table('added_columns_scratch', static function (Blueprint $table): void {
        $table->string('added')->nullable();
    });
    $second = added_columns()->claim('added_columns_scratch', ['kept', 'Added', 'later']);

    expect($first)->toBe(['Added'])
        ->and($second)->toBe(['Added', 'later'])
        ->and(added_columns()->claimed('added_columns_scratch'))->toBe(['Added', 'later'])
        ->and(added_columns()->claimed('another_table'))->toBe([]);
});

it('forgets the claims of a table and drops the record once none is left', function (): void {
    added_columns()->claim('added_columns_scratch', ['first']);
    added_columns()->claim('another_table', ['second']);

    added_columns()->forget('added_columns_scratch');

    expect(added_columns()->claimed('added_columns_scratch'))->toBe([])
        ->and(added_columns()->claimed('another_table'))->toBe(['second']);

    added_columns()->forget('another_table');

    expect(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse()
        ->and(added_columns()->claimed('another_table'))->toBeNull();
});

it('records a column of the application it makes required apart from the claims', function (): void {
    expect(added_columns()->madeRequired('added_columns_scratch'))->toBe([]);

    added_columns()->recordRequired('added_columns_scratch', 'kept');
    added_columns()->recordRequired('added_columns_scratch', 'kept');
    added_columns()->claim('added_columns_scratch', ['added']);

    expect(added_columns()->madeRequired('added_columns_scratch'))->toBe(['kept'])
        ->and(added_columns()->claimed('added_columns_scratch'))->toBe(['added']);

    added_columns()->forget('added_columns_scratch');

    expect(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse();
});

it('records a run on the table that claims nothing, and reads a record without rows as no record', function (): void {
    expect(added_columns()->recorded('added_columns_scratch'))->toBeFalse();

    expect(added_columns()->claim('added_columns_scratch', ['kept']))->toBe([])
        ->and(added_columns()->recorded('added_columns_scratch'))->toBeTrue()
        ->and(added_columns()->claimed('added_columns_scratch'))->toBe([])
        ->and(added_columns()->madeRequired('added_columns_scratch'))->toBe([])
        ->and(added_columns()->recorded('another_table'))->toBeFalse();

    // A rerun keeps one record of the run.
    added_columns()->claim('added_columns_scratch', ['kept', 'added']);

    expect(added_columns()->claimed('added_columns_scratch'))->toBe(['added'])
        ->and(DB::table(CoreTables::AddedColumns->value)->where('table_name', 'added_columns_scratch')->count())->toBe(2);

    added_columns()->forget('added_columns_scratch');

    expect(added_columns()->recorded('added_columns_scratch'))->toBeFalse()
        ->and(Schema::hasTable(CoreTables::AddedColumns->value))->toBeFalse();
});

it('reads a record table made before the change kinds as claims, and gives it the kind on the next write', function (): void {
    // The shape the branch gave the record table before the change kinds existed: claims only.
    Schema::create(CoreTables::AddedColumns->value, static function (Blueprint $table): void {
        $table->id();
        $table->string('table_name');
        $table->string('column_name');
        $table->unique(['table_name', 'column_name'], CoreTables::AddedColumns->value . '_UN');
    });
    DB::table(CoreTables::AddedColumns->value)->insert([
        ['table_name' => 'added_columns_scratch', 'column_name' => 'first'],
        ['table_name' => 'added_columns_scratch', 'column_name' => 'second'],
    ]);

    expect(added_columns()->claimed('added_columns_scratch'))->toBe(['first', 'second'])
        ->and(added_columns()->madeRequired('added_columns_scratch'))->toBe([])
        ->and(added_columns()->recorded('added_columns_scratch'))->toBeTrue();

    expect(added_columns()->claim('added_columns_scratch', ['first', 'second', 'third']))->toBe(['first', 'second', 'third']);
    added_columns()->recordRequired('added_columns_scratch', 'kept');

    expect(Schema::hasColumn(CoreTables::AddedColumns->value, 'change_kind'))->toBeTrue()
        ->and(added_columns()->claimed('added_columns_scratch'))->toBe(['first', 'second', 'third'])
        ->and(added_columns()->madeRequired('added_columns_scratch'))->toBe(['kept']);
});
