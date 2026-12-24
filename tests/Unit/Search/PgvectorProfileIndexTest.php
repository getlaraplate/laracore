<?php

declare(strict_types=1);

use Laraplate\Core\Search\Support\PgvectorProfileIndex;

const PGV_KEY = 'openai_compatible:all-MiniLM-L6-v2';

it('builds a partial hnsw expression index on the cast column', function (): void {
    $statements = PgvectorProfileIndex::statements('core_model_embeddings', PGV_KEY, 384, 'cosine');

    expect($statements)->toHaveCount(1)
        ->and($statements[0])->toStartWith('CREATE INDEX IF NOT EXISTS "me_embedding_')
        ->and($statements[0])->toContain('ON "core_model_embeddings" USING hnsw (("embedding"::vector(384)) vector_cosine_ops)')
        ->and($statements[0])->toEndWith("WHERE (\"model_key\" = '" . PGV_KEY . "')");
});

it('picks the operator class of the similarity', function (string $similarity, string $ops): void {
    expect(PgvectorProfileIndex::statements('t', PGV_KEY, 8, $similarity)[0])->toContain($ops . ')');
})->with([
    'cosine' => ['cosine', 'vector_cosine_ops'],
    'l2' => ['l2', 'vector_l2_ops'],
    'ip' => ['ip', 'vector_ip_ops'],
]);

it('rejects an unknown similarity and invalid dimensions', function (): void {
    expect(fn () => PgvectorProfileIndex::statements('t', PGV_KEY, 8, 'manhattan'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PgvectorProfileIndex::statements('t', PGV_KEY, 0, 'cosine'))->toThrow(InvalidArgumentException::class);
});

it('names the index from a hash of the key, within the identifier limit and distinct per key', function (): void {
    $odd = "weird:key/with'quote\"and\\slash" . str_repeat('x', 200);

    $names = array_map(PgvectorProfileIndex::indexName(...), [PGV_KEY, 'other:model', $odd]);

    expect(array_unique($names))->toHaveCount(3)
        ->and(PgvectorProfileIndex::indexName(PGV_KEY))->toBe($names[0]);

    foreach ($names as $name) {
        expect(mb_strlen($name))->toBeLessThanOrEqual(63)->and($name)->toMatch('/^[a-z0-9_]+$/');
    }
});

it('escapes quotes of the key in the predicate', function (): void {
    $sql = PgvectorProfileIndex::statements('t', "a'b\"c:d/e", 8, 'cosine')[0];

    expect($sql)->toContain("WHERE (\"model_key\" = 'a''b\"c:d/e')");
});

it('drops the index it creates for the same key', function (): void {
    $create = PgvectorProfileIndex::statements('t', PGV_KEY, 8, 'cosine')[0];
    $drop = PgvectorProfileIndex::dropStatement(PGV_KEY);

    expect($drop)->toBe('DROP INDEX IF EXISTS "' . PgvectorProfileIndex::indexName(PGV_KEY) . '"')
        ->and($create)->toContain('"' . PgvectorProfileIndex::indexName(PGV_KEY) . '"');
});

it('maps the similarity to the distance operator the index uses', function (string $similarity, string $operator): void {
    expect(PgvectorProfileIndex::distanceOperator($similarity))->toBe($operator);
})->with([['cosine', '<=>'], ['l2', '<->'], ['ip', '<#>']]);

it('runs ensureOnce once per key and ensure again after a drop', function (): void {
    $connection = Mockery::mock(Illuminate\Database\Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('selectOne')->andReturnUsing(static fn (string $sql): ?object => str_contains($sql, 'pg_try_advisory') ? (object) ['locked' => true] : null);
    $connection->shouldReceive('transactionLevel')->andReturn(1);
    $connection->shouldReceive('statement')->times(4);

    $index = new PgvectorProfileIndex;
    $index->ensureOnce($connection, PGV_KEY, 8, 'cosine');
    $index->ensureOnce($connection, PGV_KEY, 8, 'cosine');
    $index->ensureOnce($connection, 'other', 8, 'cosine');
    $index->drop($connection, PGV_KEY);
    $index->ensureOnce($connection, PGV_KEY, 8, 'cosine');
});

it('issues no CREATE INDEX when the index already exists', function (): void {
    $connection = Mockery::mock(Illuminate\Database\Connection::class);
    $connection->shouldReceive('selectOne')->once()->andReturn((object) ['valid' => true]);
    $connection->shouldNotReceive('statement');

    $index = new PgvectorProfileIndex;
    $index->ensure($connection, PGV_KEY, 8, 'cosine');
    $index->ensureOnce($connection, PGV_KEY, 8, 'cosine');
});

it('quotes a literal by doubling single quotes', function (): void {
    expect(PgvectorProfileIndex::quoteLiteral("a'b"))->toBe("'a''b'");
});

it('builds the index concurrently only when asked to', function (): void {
    $plain = PgvectorProfileIndex::statements('core_model_embeddings', PGV_KEY, 384, 'cosine')[0];
    $concurrent = PgvectorProfileIndex::statements('core_model_embeddings', PGV_KEY, 384, 'cosine', concurrently: true)[0];

    expect($plain)->toStartWith('CREATE INDEX IF NOT EXISTS ')
        ->and($concurrent)->toStartWith('CREATE INDEX CONCURRENTLY IF NOT EXISTS ')
        ->and(str_replace('CONCURRENTLY ', '', $concurrent))->toBe($plain);
});

it('creates the index concurrently outside a transaction and plainly inside one', function (int $level, array $expected): void {
    $connection = Mockery::mock(Illuminate\Database\Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('selectOne')->andReturn(null);
    $connection->shouldReceive('transactionLevel')->andReturn($level);
    $issued = [];
    $connection->shouldReceive('statement')->andReturnUsing(static function (string $sql) use (&$issued): bool {
        $issued[] = mb_substr($sql, 0, mb_strpos($sql, ' ON ') ?: mb_strlen($sql));

        return true;
    });

    (new PgvectorProfileIndex)->ensure($connection, PGV_KEY, 8, 'cosine');

    $name = '"' . PgvectorProfileIndex::indexName(PGV_KEY) . '"';
    expect($issued)->toBe(array_map(static fn (string $sql): string => str_replace('{name}', $name, $sql), $expected));
})->with([
    'outside a transaction' => [0, ['DROP INDEX CONCURRENTLY IF EXISTS {name}', 'CREATE INDEX CONCURRENTLY IF NOT EXISTS {name}']],
    'inside a transaction' => [1, ['CREATE INDEX IF NOT EXISTS {name}']],
]);

/**
 * A connection mock at `$level` that records every statement and catalog or lock query it gets, in
 * order; `$catalog` is what the catalog query answers (null: no index of that name).
 *
 * @param  list<array{0: string, 1: string, 2: list<mixed>}>  $log
 */
function pgv_recording_connection(int $level, ?object $catalog, array &$log, bool $lockFree = true): Illuminate\Database\Connection
{
    $connection = Mockery::mock(Illuminate\Database\Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('transactionLevel')->andReturn($level);
    $connection->shouldReceive('selectOne')->andReturnUsing(static function (string $sql, array $bindings = []) use (&$log, $catalog, $lockFree): ?object {
        $log[] = ['select', $sql, $bindings];

        return match (true) {
            str_contains($sql, 'pg_try_advisory') => (object) ['locked' => $lockFree],
            // A query that filters on validity does not see an invalid index, as PostgreSQL would answer.
            str_contains($sql, 'pg_index') => $catalog !== null && ! $catalog->valid && preg_match('/WHERE.*indisvalid/s', $sql) === 1 ? null : $catalog,
            default => null,
        };
    });
    $connection->shouldReceive('statement')->andReturnUsing(static function (string $sql) use (&$log): bool {
        $log[] = ['statement', $sql, []];

        return true;
    });

    return $connection;
}

/**
 * @param  list<array{0: string, 1: string, 2: list<mixed>}>  $log
 * @return list<string>
 */
function pgv_statements(array $log): array
{
    return array_values(array_map(
        static fn (array $entry): string => mb_substr($entry[1], 0, mb_strpos($entry[1], ' ON ') ?: mb_strlen($entry[1])),
        array_filter($log, static fn (array $entry): bool => $entry[0] === 'statement'),
    ));
}

it('never drops an index on the writer path, also an invalid one, which it takes as present', function (int $level): void {
    $log = [];
    $connection = pgv_recording_connection($level, (object) ['valid' => false], $log);

    $index = new PgvectorProfileIndex;
    $index->ensureOnce($connection, PGV_KEY, 8, 'cosine');
    $index->ensureOnce($connection, PGV_KEY, 8, 'cosine');

    expect(pgv_statements($log))->toBe([])
        ->and(count($log))->toBe(1);
})->with(['outside a transaction' => [0], 'inside a transaction' => [1]]);

it('only creates an absent index on the writer path, under the try lock of its name, and never drops', function (): void {
    $log = [];
    $connection = pgv_recording_connection(0, null, $log);
    $name = PgvectorProfileIndex::indexName(PGV_KEY);

    (new PgvectorProfileIndex)->ensureOnce($connection, PGV_KEY, 8, 'cosine');

    $sql = array_column($log, 1);

    expect(pgv_statements($log))->toBe(['CREATE INDEX CONCURRENTLY IF NOT EXISTS "' . $name . '"'])
        ->and(implode("\n", $sql))->not->toContain('DROP')
        ->and($sql[1])->toContain('pg_try_advisory_lock(hashtext(?))')
        ->and($log[1][2])->toBe([$name])
        ->and($sql[3])->toContain('pg_advisory_unlock(hashtext(?))');
});

it('leaves the build to whoever holds the lock of the name on the writer path', function (): void {
    $log = [];
    $connection = pgv_recording_connection(0, null, $log, lockFree: false);

    (new PgvectorProfileIndex)->ensureOnce($connection, PGV_KEY, 8, 'cosine');

    expect(pgv_statements($log))->toBe([]);
});

it('repairs an invalid index on the switch path under the advisory lock of its name, concurrently', function (): void {
    $log = [];
    $connection = pgv_recording_connection(0, (object) ['valid' => false], $log);
    $name = PgvectorProfileIndex::indexName(PGV_KEY);

    (new PgvectorProfileIndex)->ensure($connection, PGV_KEY, 8, 'cosine');

    $kinds = array_map(static fn (array $entry): string => match (true) {
        str_contains($entry[1], 'pg_advisory_lock') => 'lock',
        str_contains($entry[1], 'pg_advisory_unlock') => 'unlock',
        str_contains($entry[1], 'pg_index') => 'catalog',
        default => mb_substr($entry[1], 0, mb_strpos($entry[1], ' ON ') ?: mb_strlen($entry[1])),
    }, $log);

    expect($kinds)->toBe([
        'catalog',
        'lock',
        'catalog',
        'DROP INDEX CONCURRENTLY IF EXISTS "' . $name . '"',
        'CREATE INDEX CONCURRENTLY IF NOT EXISTS "' . $name . '"',
        'unlock',
    ])
        ->and($log[1][2])->toBe([$name])
        ->and($log[5][2])->toBe([$name]);
});

it('looks the index up by its name in the current schema only', function (): void {
    $log = [];
    $connection = pgv_recording_connection(0, (object) ['valid' => true], $log);

    (new PgvectorProfileIndex)->ensure($connection, PGV_KEY, 8, 'cosine');

    expect($log)->toHaveCount(1)
        ->and($log[0][1])->toContain('to_regclass(')
        ->and($log[0][1])->toContain('current_schema()')
        ->and($log[0][2])->toBe([PgvectorProfileIndex::indexName(PGV_KEY)]);
});

it('drops an index concurrently outside a transaction', function (int $level, string $expected): void {
    $log = [];
    $connection = pgv_recording_connection($level, null, $log);

    (new PgvectorProfileIndex)->drop($connection, PGV_KEY);

    expect(pgv_statements($log))->toBe([str_replace('{name}', '"' . PgvectorProfileIndex::indexName(PGV_KEY) . '"', $expected)]);
})->with([
    'outside a transaction' => [0, 'DROP INDEX CONCURRENTLY IF EXISTS {name}'],
    'inside a transaction' => [1, 'DROP INDEX IF EXISTS {name}'],
]);

it('takes a transaction-scoped try lock on the writer path inside a transaction and lets a failed CREATE surface', function (): void {
    $log = [];
    $connection = Mockery::mock(Illuminate\Database\Connection::class);
    $connection->shouldReceive('getTablePrefix')->andReturn('');
    $connection->shouldReceive('transactionLevel')->andReturn(1);
    $connection->shouldReceive('selectOne')->andReturnUsing(static function (string $sql, array $bindings = []) use (&$log): ?object {
        $log[] = $sql;

        return str_contains($sql, 'advisory') && str_contains($sql, 'try') ? (object) ['locked' => true] : null;
    });
    $failure = new RuntimeException('could not create the index');
    $connection->shouldReceive('statement')->andThrow($failure);

    $thrown = null;

    try {
        (new PgvectorProfileIndex)->ensureOnce($connection, PGV_KEY, 8, 'cosine');
    } catch (RuntimeException $exception) {
        $thrown = $exception;
    }

    expect($thrown)->toBe($failure)
        ->and(implode("\n", $log))->toContain('pg_try_advisory_xact_lock(hashtext(?))')
        ->and(implode("\n", $log))->not->toContain('pg_advisory_unlock');
});
