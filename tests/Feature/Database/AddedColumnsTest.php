<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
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
