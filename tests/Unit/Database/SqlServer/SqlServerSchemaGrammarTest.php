<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SqlServerConnection;
use Laraplate\Core\Database\SqlServer\SqlServerSchemaGrammar;

/**
 * @param  list<array{string, string}>  $existing  `[child, parent]` of the cascading keys already in the database.
 * @param  callable(Blueprint): void  $define
 * @return list<string>
 */
function sqlserverForeignKeys(array $existing, callable $define, string $table = 'child'): array
{
    $connection = Mockery::mock(SqlServerConnection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getConfig')->andReturn(null);
    $connection->shouldReceive('select')->andReturn(array_map(static fn (array $edge): object => (object) ['child' => $edge[0], 'parent' => $edge[1]], $existing));
    $grammar = new SqlServerSchemaGrammar($connection);
    $connection->shouldReceive('getSchemaGrammar')->andReturn($grammar);

    $blueprint = new Blueprint($connection, $table);
    $define($blueprint);

    return array_values(array_filter($blueprint->toSql(), static fn (string $sql): bool => str_contains($sql, 'foreign key')));
}

it('writes restrict as no action', function (): void {
    $sql = sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id')->references('id')->on('parent')->restrictOnDelete());

    expect($sql)->toHaveCount(1)
        ->and($sql[0])->toContain('on delete no action')
        ->and($sql[0])->not->toContain('restrict');
});

it('keeps cascade and set null on a key that creates no second path', function (): void {
    $sql = sqlserverForeignKeys([], static function (Blueprint $table): void {
        $table->foreign('a_id')->references('id')->on('a')->cascadeOnDelete();
        $table->foreign('b_id')->references('id')->on('b')->nullOnDelete();
    });

    expect($sql[0])->toContain('on delete cascade')
        ->and($sql[1])->toContain('on delete set null');
});

it('turns a key to its own table into no action', function (): void {
    $sql = sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id')->references('id')->on('child')->nullOnDelete());

    expect($sql[0])->toContain('on delete no action');
});

it('keeps the first cascade of a closure table and refuses the second one to the same parent', function (): void {
    $sql = sqlserverForeignKeys([], static function (Blueprint $table): void {
        $table->foreign('ancestor_id')->references('id')->on('nodes')->cascadeOnDelete();
        $table->foreign('descendant_id')->references('id')->on('nodes')->cascadeOnDelete();
    });

    expect($sql[0])->toContain('on delete cascade')
        ->and($sql[1])->toContain('on delete no action');
});

it('refuses a cascade that would reach the table through two paths, using the keys already in the database', function (): void {
    // entities -> presettables and entities -> taxonomies exist; presettables -> taxonomies would be the second path.
    $sql = sqlserverForeignKeys(
        [['presettables', 'entities'], ['taxonomies', 'entities']],
        static fn (Blueprint $table) => $table->foreign('presettable_id')->references('id')->on('presettables')->cascadeOnDelete(),
        'taxonomies',
    );

    expect($sql[0])->toContain('on delete no action');
});

it('refuses a cascade that closes a cycle', function (): void {
    $sql = sqlserverForeignKeys(
        [['b', 'a']],
        static fn (Blueprint $table) => $table->foreign('b_id')->references('id')->on('b')->cascadeOnDelete(),
        'a',
    );

    expect($sql[0])->toContain('on delete no action');
});
