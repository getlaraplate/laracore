<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Database\UsernameBackfill;
use Laraplate\Core\Tests\Stubs\Database\Db2PretendConnection;

/*
 * The Db2 grammar cannot compile a column change, so the backfill makes the username required with SQL. The
 * pretend connection records that SQL without a Db2 server; the `db2` group proves it on Db2 for LUW.
 */

/**
 * @return list<string>
 */
function username_backfill_db2_required_sql(string $driver, bool $nullable = false): array
{
    $sql = Db2PretendConnection::capture(static function () use ($nullable): void {
        /** @var Connection $connection */
        $connection = DB::connection();
        $backfill = new UsernameBackfill($connection);
        $nullable ? $backfill->makeNullable('users') : $backfill->makeRequired('users');
    }, $driver);

    return array_values(array_filter($sql, static fn (string $statement): bool => str_starts_with($statement, 'ALTER') || str_starts_with($statement, 'CALL')));
}

it('alters the column and reorganises the table on Db2 for LUW', function (): void {
    expect(username_backfill_db2_required_sql('db2_expressc_odbc'))->toBe([
        'ALTER TABLE LARAPLATE.users ALTER COLUMN username SET NOT NULL',
        "CALL SYSPROC.ADMIN_CMD('REORG TABLE LARAPLATE.users')",
    ]);
});

it('only alters the column on Db2 for i', function (string $driver): void {
    expect(username_backfill_db2_required_sql($driver))->toBe([
        'ALTER TABLE LARAPLATE.users ALTER COLUMN username SET NOT NULL',
    ]);
})->with(['db2_ibmi_odbc', 'db2_ibmi_ibm']);

it('drops the NOT NULL again on rollback, with the REORG on Db2 for LUW only', function (): void {
    expect(username_backfill_db2_required_sql('db2_expressc_odbc', nullable: true))->toBe([
        'ALTER TABLE LARAPLATE.users ALTER COLUMN username DROP NOT NULL',
        "CALL SYSPROC.ADMIN_CMD('REORG TABLE LARAPLATE.users')",
    ])
        ->and(username_backfill_db2_required_sql('db2_ibmi_odbc', nullable: true))->toBe([
            'ALTER TABLE LARAPLATE.users ALTER COLUMN username DROP NOT NULL',
        ]);
});
