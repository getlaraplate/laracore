<?php

declare(strict_types=1);

use Illuminate\Database\PostgresConnection;

/*
 * DB_EMULATE_PREPARES relies on the framework binding booleans as `'true'` / `'false'`
 * on pgsql, which Laravel does natively from 13.17. Core used to override the
 * connection for it; these tests guard the framework behaviour that replaced it.
 */

it('binds booleans as boolean literals when prepares are emulated', function (): void {
    $connection = new PostgresConnection(static fn (): null => null, 'laraplate', '', ['options' => [PDO::ATTR_EMULATE_PREPARES => true]]);

    expect($connection->prepareBindings([true, false, 1, 'x']))->toBe(['true', 'false', 1, 'x']);
});

it('keeps integer booleans with native prepares', function (): void {
    $connection = new PostgresConnection(static fn (): null => null, 'laraplate', '', ['options' => []]);

    expect($connection->prepareBindings([true, false]))->toBe([1, 0]);
});
