<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SqlServerConnection;
use Laraplate\Core\Database\SqlServer\ForeignKeyEmulation;
use Laraplate\Core\Database\SqlServer\SqlServerSchemaGrammar;

/**
 * @param  list<array{string, string}>  $existing  `[child, parent]` of the cascading keys already in the database.
 * @param  callable(Blueprint): void  $define
 * @return list<string>
 */
function sqlserverForeignKeys(array $existing, callable $define, string $table = 'child'): array
{
    return array_values(array_filter(
        sqlserverBlueprint($existing, $define, $table)->toSql(),
        static fn (string $sql): bool => str_contains($sql, 'foreign key') || str_contains($sql, 'trigger') || str_contains($sql, 'nocheck'),
    ));
}

/**
 * @param  list<array{string, string}>  $existing  `[child, parent]` of the cascading keys already in the database.
 * @param  callable(Blueprint): void  $define
 * @param  list<string>  $disabled  Names of the keys the catalog holds for the table.
 */
function sqlserverBlueprint(array $existing, callable $define, string $table = 'child', array $disabled = []): Blueprint
{
    return sqlserverBlueprintOn(sqlserverConnection($existing, $disabled), $define, $table);
}

/**
 * @param  list<array{string, string}>  $existing
 * @param  list<string>  $disabled  Names of the keys the catalog holds for the table.
 * @param  list<array{string, string, string}>  $all_keys  `[schema, table, key]` of every key of the database.
 * @param  list<string>  $triggers  Names of the triggers of the database.
 * @param  list<array{string, list<mixed>}>  $log  Receives `[query, bindings]` of every catalog read.
 * @param  list<array{string, string, string, string, string}>  $disabled_keys  `[key, child, parent, child column, parent column]` of every disabled key that touches the table.
 */
function sqlserverConnection(array $existing, array $disabled = [], array $all_keys = [], array $triggers = [], array &$log = [], array $disabled_keys = []): SqlServerConnection
{
    $connection = Mockery::mock(SqlServerConnection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('getConfig')->andReturn(null);
    $connection->shouldReceive('select')->andReturnUsing(
        static function (string $query, array $bindings = []) use ($existing, $disabled, $all_keys, $triggers, &$log, $disabled_keys): array {
            $log[] = [$query, $bindings];

            return match (true) {
                str_contains($query, 'is_disabled = 1') => array_map(static fn (array $key): object => (object) ['name' => $key[0], 'child' => $key[1], 'parent' => $key[2], 'child_column' => $key[3], 'parent_column' => $key[4]], $disabled_keys),
                str_contains($query, 'sys.triggers') => array_map(static fn (string $name): object => (object) ['name' => $name], $triggers),
                str_contains($query, 'parent_object_id = object_id') => array_map(static fn (string $name): object => (object) ['name' => $name], $disabled),
                str_contains($query, 'schema_name(') => array_map(static fn (array $key): object => (object) ['schema' => $key[0], 'child' => $key[1], 'name' => $key[2]], $all_keys),
                default => array_map(static fn (array $edge): object => (object) ['child' => $edge[0], 'parent' => $edge[1]], $existing),
            };
        },
    );

    return $connection;
}

/**
 * @param  callable(Blueprint): void  $define
 */
function sqlserverBlueprintOn(SqlServerConnection $connection, callable $define, string $table): Blueprint
{
    $grammar = new SqlServerSchemaGrammar($connection);
    $connection->shouldReceive('getSchemaGrammar')->andReturn($grammar);

    $blueprint = new Blueprint($connection, $table);
    $define($blueprint);

    return $blueprint;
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

it('emulates a set null key to its own table', function (): void {
    $sql = sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id', 'child_parent_FK')->references('id')->on('child')->nullOnDelete());

    expect($sql)->toHaveCount(4)
        ->and($sql[0])->toContain('on delete no action')
        ->and($sql[1])->toBe('alter table "child" nocheck constraint "child_parent_FK"')
        ->and($sql[2])->toContain('create trigger "child_parent_FK_ad" on "child" after delete')
        ->and($sql[2])->toContain('set "parent_id" = null')
        ->and($sql[2])->toContain('inner join deleted on "child"."parent_id" = deleted."id"')
        ->and($sql[2])->toContain('throw 50547')
        ->and($sql[3])->toContain('create trigger "child_parent_FK_ck" on "child" after insert, update')
        ->and($sql[3])->toContain('"parent_id" is not null')
        ->and($sql[3])->toContain('not exists (select 1 from "child" with (readcommittedlock) where "child"."id" = inserted."parent_id")')
        ->and($sql[3])->toContain('throw 50547');
});

it('checks a child key only when its own columns are written', function (): void {
    $sql = sqlserverForeignKeys(
        [['presettables', 'entities'], ['taxonomies', 'entities']],
        static fn (Blueprint $table) => $table->foreign('presettable_id', 'tax_presettable_FK')->references('id')->on('presettables')->cascadeOnDelete(),
        'taxonomies',
    );

    expect($sql[3])->toContain('if (update("presettable_id")) and exists');
});

it('emulates the second cascade of a closure table with its own trigger names', function (): void {
    $sql = sqlserverForeignKeys([], static function (Blueprint $table): void {
        $table->foreign('ancestor_id', 'closure_ancestor_FK')->references('id')->on('nodes')->cascadeOnDelete();
        $table->foreign('descendant_id', 'closure_descendant_FK')->references('id')->on('nodes')->cascadeOnDelete();
    }, 'nodes_closure');

    expect($sql)->toHaveCount(5)
        ->and($sql[0])->toContain('on delete cascade')
        ->and($sql[1])->toContain('on delete no action')
        ->and($sql[2])->toBe('alter table "nodes_closure" nocheck constraint "closure_descendant_FK"')
        ->and($sql[3])->toContain('create trigger "closure_descendant_FK_ad" on "nodes" after delete')
        ->and($sql[3])->toContain('delete "nodes_closure" from "nodes_closure" with (readcommittedlock) inner join deleted on "nodes_closure"."descendant_id" = deleted."id"')
        ->and($sql[4])->toContain('create trigger "closure_descendant_FK_ck" on "nodes_closure" after insert, update')
        ->and($sql[3])->not->toContain('closure_ancestor_FK');
});

it('emulates a cascade that would reach the table by a second path', function (): void {
    $sql = sqlserverForeignKeys(
        [['presettables', 'entities'], ['taxonomies', 'entities']],
        static fn (Blueprint $table) => $table->foreign('presettable_id', 'tax_presettable_FK')->references('id')->on('presettables')->cascadeOnDelete(),
        'taxonomies',
    );

    expect($sql)->toHaveCount(4)
        ->and($sql[0])->toContain('on delete no action')
        ->and($sql[2])->toContain('create trigger "tax_presettable_FK_ad" on "presettables" after delete')
        ->and($sql[2])->toContain('delete "taxonomies" from "taxonomies" with (readcommittedlock) inner join deleted on')
        ->and($sql[3])->toContain('on "taxonomies" after insert, update');
});

it('refuses a self-referencing cascade and names the key', function (): void {
    expect(fn () => sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id', 'child_parent_FK')->references('id')->on('child')->cascadeOnDelete()))
        ->toThrow(LogicException::class, 'child_parent_FK')
        ->and(fn () => sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id', 'child_parent_FK')->references('id')->on('child')->cascadeOnDelete()))
        ->toThrow(LogicException::class, 'recursive_triggers');
});

it('refuses a cascading on update that SQL Server would refuse', function (): void {
    expect(fn () => sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id', 'child_parent_FK')->references('id')->on('child')->cascadeOnUpdate()))
        ->toThrow(LogicException::class, 'on update');
});

it('refuses to emulate an action other than cascade and set null', function (): void {
    $blueprint = sqlserverBlueprint([], static fn (Blueprint $table) => $table->foreign('a_id', 'child_a_FK')->references('id')->on('a'));
    $grammar = new SqlServerSchemaGrammar(Mockery::mock(SqlServerConnection::class));

    expect(fn () => ForeignKeyEmulation::statements($grammar, $blueprint, $blueprint->getCommands()[0], 'set default', 'key sql'))
        ->toThrow(LogicException::class, 'child_a_FK');
});

it('emulates a composite key with every column in the joins and the guard', function (): void {
    $sql = sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign(['a_id', 'b_id'], 'child_ab_FK')->references(['id', 'other_id'])->on('child')->nullOnDelete());

    expect($sql[2])->toContain('set "a_id" = null, "b_id" = null')
        ->and($sql[2])->toContain('inner join deleted on "child"."a_id" = deleted."id" and "child"."b_id" = deleted."other_id"')
        ->and($sql[3])->toContain('if (update("a_id") or update("b_id")) and exists')
        ->and($sql[3])->toContain('inserted."a_id" is not null and inserted."b_id" is not null')
        ->and($sql[3])->toContain('"child"."id" = inserted."a_id" and "child"."other_id" = inserted."b_id"');
});

it('compiles the same statements every time the blueprint is compiled', function (): void {
    $blueprint = sqlserverBlueprint([], static function (Blueprint $table): void {
        $table->foreign('ancestor_id', 'closure_ancestor_FK')->references('id')->on('nodes')->cascadeOnDelete();
        $table->foreign('descendant_id', 'closure_descendant_FK')->references('id')->on('nodes')->cascadeOnDelete();
        $table->foreign('owner_id', 'closure_owner_FK')->references('id')->on('owners')->restrictOnDelete();
    }, 'nodes_closure');

    $first = $blueprint->toSql();

    expect($blueprint->toSql())->toBe($first)
        ->and($first)->toHaveCount(6);
});

it('drops the two triggers of a foreign key it drops', function (): void {
    $sql = sqlserverBlueprint([], static fn (Blueprint $table) => $table->dropForeign('child_parent_FK'))->toSql();

    expect($sql)->toBe([
        'drop trigger if exists "child_parent_FK_ad", "child_parent_FK_ck"; alter table "child" drop constraint "child_parent_FK"',
    ]);
});

it('drops the parent triggers of the emulated keys of a table it drops', function (): void {
    $drop = sqlserverBlueprint([], static fn (Blueprint $table) => $table->drop(), 'child', ['child_parent_FK', 'child_other_FK'])->toSql();
    $drop_if_exists = sqlserverBlueprint([], static fn (Blueprint $table) => $table->dropIfExists(), 'child', ['child_parent_FK'])->toSql();

    expect($drop)->toBe([
        'drop trigger if exists "child_parent_FK_ad", "child_other_FK_ad"; drop table "child"',
    ])
        ->and($drop_if_exists)->toHaveCount(1)
        ->and($drop_if_exists[0])->toStartWith('drop trigger if exists "child_parent_FK_ad"; ')
        ->and($drop_if_exists[0])->toEndWith('drop table "child"');
});

it('drops a table with no emulated key as Laravel does', function (): void {
    expect(sqlserverBlueprint([], static fn (Blueprint $table) => $table->drop())->toSql())->toBe(['drop table "child"']);
});

it('cuts and hashes trigger names past 128 characters', function (): void {
    $key = str_repeat('k', 130);
    $names = ForeignKeyEmulation::triggerNames($key);

    expect(mb_strlen($names['delete']))->toBeLessThanOrEqual(128)
        ->and(mb_strlen($names['check']))->toBeLessThanOrEqual(128)
        ->and($names['delete'])->toEndWith('_ad')
        ->and($names['check'])->toEndWith('_ck')
        ->and($names['delete'])->not->toBe(ForeignKeyEmulation::triggerNames(str_repeat('k', 129) . 'x')['delete']);
});

it('leaves short trigger names as they are', function (): void {
    expect(ForeignKeyEmulation::triggerNames('abc'))->toBe(['delete' => 'abc_ad', 'check' => 'abc_ck']);
});

it('emulates the second key of a closure table declared without names', function (): void {
    $sql = sqlserverForeignKeys([], static function (Blueprint $table): void {
        $table->foreign('ancestor_id')->references('id')->on('nodes')->cascadeOnDelete();
        $table->foreign('descendant_id')->references('id')->on('nodes')->cascadeOnDelete();
    });

    expect($sql[0])->toContain('on delete cascade')
        ->and($sql[1])->toContain('on delete no action')
        ->and($sql)->toHaveCount(5);
});

it('emulates a cascade that closes a cycle', function (): void {
    $sql = sqlserverForeignKeys(
        [['b', 'a']],
        static fn (Blueprint $table) => $table->foreign('b_id')->references('id')->on('b')->cascadeOnDelete(),
        'a',
    );

    expect($sql[0])->toContain('on delete no action')
        ->and($sql[2])->toContain('create trigger');
});

it('re-enables the constraints but leaves the emulated keys disabled', function (): void {
    $log = [];
    $connection = sqlserverConnection([], [], [
        ['dbo', 'child', 'child_parent_FK'],
        ['dbo', 'child', 'other_FK'],
    ], ['child_parent_FK_ad', 'child_parent_FK_ck', 'unrelated_trigger'], $log);
    $grammar = new SqlServerSchemaGrammar($connection);

    $sql = $grammar->compileEnableForeignKeyConstraints();

    expect($sql)->toStartWith((new Illuminate\Database\Schema\Grammars\SqlServerGrammar($connection))->compileEnableForeignKeyConstraints())
        ->and($sql)->toContain('alter table "dbo"."child" nocheck constraint "child_parent_FK"')
        ->and($sql)->not->toContain('other_FK');
});

it('re-enables the constraints unchanged when no key is emulated', function (): void {
    $connection = sqlserverConnection([], [], [['dbo', 'child', 'other_FK']], []);

    expect((new SqlServerSchemaGrammar($connection))->compileEnableForeignKeyConstraints())
        ->toBe((new Illuminate\Database\Schema\Grammars\SqlServerGrammar($connection))->compileEnableForeignKeyConstraints());
});

it('reads every key of the table, not only the disabled ones, when it drops a table', function (): void {
    $log = [];
    $connection = sqlserverConnection([], ['child_parent_FK'], [], [], $log);
    sqlserverBlueprintOn($connection, static fn (Blueprint $table) => $table->drop(), 'child')->toSql();

    expect($log)->toHaveCount(1)
        ->and($log[0][0])->not->toContain('is_disabled')
        ->and($log[0][1])->toBe(['child']);
});

/**
 * @param  callable(Blueprint): void  $define
 * @return list<string>
 */
function sqlserverRename(callable $define, string $table = 'child'): array
{
    $keys = [['child_parent_FK', 'child', 'parent', 'parent_id', 'id']];
    $triggers = ['child_parent_FK_ad', 'child_parent_FK_ck'];
    $log = [];
    $connection = sqlserverConnection([], [], [], $triggers, $log, $keys);

    return sqlserverBlueprintOn($connection, $define, $table)->toSql();
}

it('refuses to rename a table that owns an emulated key', function (): void {
    expect(fn () => sqlserverRename(static fn (Blueprint $table) => $table->rename('renamed'), 'child'))
        ->toThrow(LogicException::class, 'child_parent_FK')
        ->and(fn () => sqlserverRename(static fn (Blueprint $table) => $table->rename('renamed'), 'child'))
        ->toThrow(LogicException::class, 'Drop the foreign key');
});

it('refuses to rename a table an emulated key references', function (): void {
    expect(fn () => sqlserverRename(static fn (Blueprint $table) => $table->rename('renamed'), 'parent'))
        ->toThrow(LogicException::class, 'child_parent_FK');
});

it('renames a table no emulated key depends on', function (): void {
    $log = [];
    $connection = sqlserverConnection([], [], [], [], $log);

    expect(sqlserverBlueprintOn($connection, static fn (Blueprint $table) => $table->rename('renamed'), 'plain')->toSql())
        ->toBe(['sp_rename N\'"plain"\', "renamed"']);
});

it('ignores a disabled key that has no emulation triggers when it renames a table', function (): void {
    $log = [];
    $connection = sqlserverConnection([], [], [], ['unrelated_trigger'], $log, [['child_parent_FK', 'child', 'parent', 'parent_id', 'id']]);

    expect(sqlserverBlueprintOn($connection, static fn (Blueprint $table) => $table->rename('renamed'), 'child')->toSql())->toHaveCount(1);
});

it('refuses to rename a column of an emulated key on either side', function (): void {
    expect(fn () => sqlserverRename(static fn (Blueprint $table) => $table->renameColumn('parent_id', 'owner_id'), 'child'))
        ->toThrow(LogicException::class, 'child_parent_FK')
        ->and(fn () => sqlserverRename(static fn (Blueprint $table) => $table->renameColumn('id', 'uid'), 'parent'))
        ->toThrow(LogicException::class, 'Drop the foreign key');
});

it('renames a column that is no part of an emulated key', function (): void {
    expect(sqlserverRename(static fn (Blueprint $table) => $table->renameColumn('title', 'name'), 'child'))->toHaveCount(1)
        ->and(sqlserverRename(static fn (Blueprint $table) => $table->renameColumn('title', 'name'), 'parent'))->toHaveCount(1)
        ->and(sqlserverRename(static fn (Blueprint $table) => $table->renameColumn('id', 'uid'), 'child'))->toHaveCount(1);
});

it('refuses an on update cascade on an emulated key and names the key', function (): void {
    expect(fn () => sqlserverForeignKeys([['a', 'b']], static fn (Blueprint $table) => $table->foreign('b_id', 'a_b_FK')->references('id')->on('b')->cascadeOnDelete()->cascadeOnUpdate(), 'a'))
        ->toThrow(LogicException::class, 'a_b_FK')
        ->and(fn () => sqlserverForeignKeys([['a', 'b']], static fn (Blueprint $table) => $table->foreign('b_id', 'a_b_FK')->references('id')->on('b')->cascadeOnDelete()->nullOnUpdate(), 'a'))
        ->toThrow(LogicException::class, 'on update');
});

it('allows no action on update on an emulated key', function (): void {
    $sql = sqlserverForeignKeys([['a', 'b']], static fn (Blueprint $table) => $table->foreign('b_id', 'a_b_FK')->references('id')->on('b')->cascadeOnDelete()->restrictOnUpdate(), 'a');

    expect($sql)->toHaveCount(4);
});

it('reads the emulation triggers with locking reads', function (): void {
    $sql = sqlserverForeignKeys([], static fn (Blueprint $table) => $table->foreign('parent_id', 'child_parent_FK')->references('id')->on('child')->nullOnDelete());
    $cascade = sqlserverForeignKeys([['a', 'b']], static fn (Blueprint $table) => $table->foreign('b_id', 'a_b_FK')->references('id')->on('b')->cascadeOnDelete(), 'a');

    expect($sql[3])->toContain('from "child" with (readcommittedlock) where')
        ->and($sql[2])->toContain('from "child" with (readcommittedlock) inner join deleted')
        ->and($cascade[2])->toContain('delete "a" from "a" with (readcommittedlock) inner join deleted')
        ->and($cascade[3])->toContain('from "b" with (readcommittedlock) where');
});
