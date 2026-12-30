<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Laraplate\Core\Database\Copy\LoadMode;

/**
 * A SQL Server connection that records the statements and fails the ones containing `$failing`.
 *
 * @param  ArrayObject<int, string>  $ran
 */
function load_mode_sqlserver_connection(ArrayObject $ran, ?string $failing = null): Connection
{
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('select')->andReturnUsing(static fn (string $query): array => str_contains($query, 'sys.foreign_keys')
        ? [(object) ['table_name' => '[dbo].[child]', 'name' => '[child_parent_FK]']]
        : [(object) ['table_name' => '[dbo].[parent]', 'name' => '[trg_parent]']]);
    $connection->shouldReceive('statement')->andReturnUsing(static function (string $statement) use ($ran, $failing): bool {
        if ($failing !== null && str_contains($statement, $failing)) {
            throw new RuntimeException('the copied rows violate it');
        }

        $ran->append($statement);

        return true;
    });

    return $connection;
}

it('supports SQL Server', function (): void {
    expect(LoadMode::supports('sqlsrv'))->toBeTrue();
});

it('switches the foreign keys and the triggers of SQL Server off, then on again', function (): void {
    $ran = new ArrayObject();
    $load = new LoadMode(load_mode_sqlserver_connection($ran), 'sqlsrv');

    $load->begin();
    $failures = $load->end();

    expect($failures)->toBe([])
        ->and($ran->getArrayCopy())->toBe([
            'ALTER TABLE [dbo].[child] NOCHECK CONSTRAINT [child_parent_FK]',
            'DISABLE TRIGGER [trg_parent] ON [dbo].[parent]',
            'ALTER TABLE [dbo].[child] WITH CHECK CHECK CONSTRAINT [child_parent_FK]',
            'ENABLE TRIGGER [trg_parent] ON [dbo].[parent]',
        ]);
});

it('reports a SQL Server constraint the copied rows violate and still enables the triggers', function (): void {
    $ran = new ArrayObject();
    $load = new LoadMode(load_mode_sqlserver_connection($ran, 'WITH CHECK CHECK'), 'sqlsrv');

    $load->begin();
    $failures = $load->end();

    expect($failures)->toHaveCount(1)
        ->and($failures[0])->toContain('[child_parent_FK]')
        ->and($failures[0])->toContain('the copied rows violate it')
        ->and($ran->getArrayCopy())->toContain('ENABLE TRIGGER [trg_parent] ON [dbo].[parent]');
});
