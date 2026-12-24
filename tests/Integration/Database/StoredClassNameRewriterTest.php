<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\StoredClassNameRewriter;
use Laraplate\Core\Database\StoredDocumentsRewrite;
use Laraplate\Core\Support\LegacyModuleNamespace;
use Laraplate\Core\Tests\Stubs\Database\StoredClassNamesFixture;
use Laraplate\Core\Tests\Stubs\FakeModuleNamespaceResolver;

uses()->group('db2', 'engines');

/*
 * The rewriter of stored class names reads the distinct values of a column that hold a module root, lets the
 * namespace map decide each new value and updates the rows that hold the old one. It works on the default
 * connection, so the Db2 workflow runs it against Db2.
 */

beforeEach(function (): void {
    Schema::create('stored_class_names_stub', static function (Blueprint $table): void {
        $table->id();
        $table->string('class_name')->nullable();
        $table->json('payload')->nullable();
    });
    Schema::create('stored_class_names_pivot_stub', static function (Blueprint $table): void {
        $table->unsignedBigInteger('owner_ref');
        $table->string('class_name');
    });
});

afterEach(function (): void {
    Schema::dropIfExists('stored_class_names_stub');
    Schema::dropIfExists('stored_class_names_pivot_stub');
});

function stored_class_name_rewriter(): StoredClassNameRewriter
{
    return new StoredClassNameRewriter(StoredClassNamesFixture::namespace());
}

function stored_class_names_connection(): ConnectionInterface
{
    return app('db')->connection();
}

/**
 * @return list<string>
 */
function stored_class_names_in(string $table, string $column = 'class_name'): array
{
    return array_values(array_map(
        static fn (mixed $value): string => is_scalar($value) ? (string) $value : '',
        stored_class_names_connection()->table($table)->orderBy($table === 'stored_class_names_stub' ? 'id' : 'owner_ref')->pluck($column)->all(),
    ));
}

/**
 * @return list<string>
 */
function stored_class_names_original(): array
{
    return ['Modules\\Core\\Models\\User', ...StoredClassNamesFixture::FOREIGN_VALUES, 'Modules\\Core\\Models\\User'];
}

/**
 * @param  list<string>  $values
 */
function seed_stored_class_names(array $values): void
{
    foreach ($values as $value) {
        stored_class_names_connection()->table('stored_class_names_stub')->insert(['class_name' => $value]);
    }
}

it('rewrites only the Laraplate class names and counts the rows it changed', function (): void {
    seed_stored_class_names(stored_class_names_original());

    $changed = stored_class_name_rewriter()->forward(stored_class_names_connection(), 'stored_class_names_stub', 'class_name');

    expect($changed)->toBe(2)
        ->and(stored_class_names_in('stored_class_names_stub'))->toBe([
            'Laraplate\\Core\\Models\\User',
            ...StoredClassNamesFixture::FOREIGN_VALUES,
            'Laraplate\\Core\\Models\\User',
        ]);
});

it('changes nothing on a second run', function (): void {
    seed_stored_class_names(stored_class_names_original());
    $rewriter = stored_class_name_rewriter();
    $rewriter->forward(stored_class_names_connection(), 'stored_class_names_stub', 'class_name');
    $after_first = stored_class_names_in('stored_class_names_stub');

    expect($rewriter->forward(stored_class_names_connection(), 'stored_class_names_stub', 'class_name'))->toBe(0)
        ->and(stored_class_names_in('stored_class_names_stub'))->toBe($after_first);
});

it('restores the original rows going backward', function (): void {
    seed_stored_class_names(stored_class_names_original());
    $rewriter = stored_class_name_rewriter();
    $rewriter->forward(stored_class_names_connection(), 'stored_class_names_stub', 'class_name');

    expect($rewriter->backward(stored_class_names_connection(), 'stored_class_names_stub', 'class_name'))->toBe(2)
        ->and(stored_class_names_in('stored_class_names_stub'))->toBe(stored_class_names_original());
});

it('rewrites a pivot table that has no id', function (): void {
    foreach (stored_class_names_original() as $index => $value) {
        stored_class_names_connection()->table('stored_class_names_pivot_stub')->insert(['owner_ref' => $index, 'class_name' => $value]);
    }

    expect(stored_class_name_rewriter()->forward(stored_class_names_connection(), 'stored_class_names_pivot_stub', 'class_name'))->toBe(2)
        ->and(stored_class_names_in('stored_class_names_pivot_stub'))->toBe([
            'Laraplate\\Core\\Models\\User',
            ...StoredClassNamesFixture::FOREIGN_VALUES,
            'Laraplate\\Core\\Models\\User',
        ]);
});

it('returns 0 for a table or a column that does not exist', function (string $table, string $column): void {
    $rewriter = stored_class_name_rewriter();

    expect($rewriter->forward(stored_class_names_connection(), $table, $column))->toBe(0)
        ->and($rewriter->backward(stored_class_names_connection(), $table, $column))->toBe(0)
        ->and($rewriter->forwardJson(stored_class_names_connection(), $table, $column))->toEqual(new StoredDocumentsRewrite(0, 0))
        ->and($rewriter->backwardJson(stored_class_names_connection(), $table, $column))->toEqual(new StoredDocumentsRewrite(0, 0));
})->with([
    'missing table' => ['stored_class_names_missing_stub', 'class_name'],
    'missing column' => ['stored_class_names_stub', 'missing_column'],
]);

it('changes nothing while no Laraplate module has left the old root', function (): void {
    seed_stored_class_names(stored_class_names_original());
    $roots = array_combine(LegacyModuleNamespace::NAMES, array_map(
        static fn (string $name): string => 'Modules\\' . $name,
        LegacyModuleNamespace::NAMES,
    ));
    $rewriter = new StoredClassNameRewriter(new LegacyModuleNamespace(new FakeModuleNamespaceResolver($roots)));

    expect($rewriter->forward(stored_class_names_connection(), 'stored_class_names_stub', 'class_name'))->toBe(0)
        ->and(stored_class_names_in('stored_class_names_stub'))->toBe(stored_class_names_original());
});

it('rewrites the class names inside a JSON column row by row, and back', function (): void {
    $documents = [
        (string) json_encode(['morph_types' => ['Modules\\Core\\Models\\User', 'Modules\\Shop\\Models\\Order']]),
        ...array_map(static fn (string $value): string => (string) json_encode(['type' => $value]), StoredClassNamesFixture::FOREIGN_VALUES),
    ];

    foreach ($documents as $document) {
        stored_class_names_connection()->table('stored_class_names_stub')->insert(['payload' => $document]);
    }

    // The documents as the database stores them: a MySQL JSON column normalizes the text it is given.
    $documents = stored_class_names_in('stored_class_names_stub', 'payload');
    $rewriter = stored_class_name_rewriter();

    expect($rewriter->forwardJson(stored_class_names_connection(), 'stored_class_names_stub', 'payload')->changed)->toBe(1)
        ->and(json_decode(stored_class_names_in('stored_class_names_stub', 'payload')[0], true))
        ->toBe(['morph_types' => ['Laraplate\\Core\\Models\\User', 'Modules\\Shop\\Models\\Order']])
        ->and(array_slice(stored_class_names_in('stored_class_names_stub', 'payload'), 1))->toBe(array_slice($documents, 1))
        ->and($rewriter->forwardJson(stored_class_names_connection(), 'stored_class_names_stub', 'payload')->changed)->toBe(0)
        ->and($rewriter->backwardJson(stored_class_names_connection(), 'stored_class_names_stub', 'payload')->changed)->toBe(1)
        ->and(stored_class_names_in('stored_class_names_stub', 'payload'))->toBe($documents);
});

it('counts the JSON documents it leaves whole because a part of them looks serialized', function (): void {
    $documents = [
        (string) json_encode(['type' => 'Modules\\Core\\Models\\User']),
        (string) json_encode(['type' => 'Modules\\Core\\Models\\User', 'cached' => 'O:24:"Modules\\Core\\Models\\User":0:{}']),
        (string) json_encode(['cached' => 'a:1:{i:0;s:24:"Modules\\Core\\Models\\User";}']),
        (string) json_encode(['cached' => 's:3:"abc";']),
    ];

    foreach ($documents as $document) {
        stored_class_names_connection()->table('stored_class_names_stub')->insert(['payload' => $document]);
    }

    $documents = stored_class_names_in('stored_class_names_stub', 'payload');
    $rewritten = stored_class_name_rewriter()->forwardJson(stored_class_names_connection(), 'stored_class_names_stub', 'payload');

    expect($rewritten)->toEqual(new StoredDocumentsRewrite(changed: 1, skippedSerialized: 2))
        ->and(array_slice(stored_class_names_in('stored_class_names_stub', 'payload'), 1))->toBe(array_slice($documents, 1));
});

it('rewrites every JSON document across the chunk boundary, the rows on both sides of it included', function (): void {
    $chunk = new ReflectionClassConstant(StoredClassNameRewriter::class, 'JSON_CHUNK')->getValue();
    $rows = $chunk * 2 + 5;
    $old = (string) json_encode(['morph_types' => ['Modules\\Core\\Models\\User']]);
    $foreign = (string) json_encode(['morph_types' => ['Modules\\Blog\\Models\\Post']]);

    // Every seventh row names the Blog module the namespace map leaves alone, so the rows to rewrite are not contiguous.
    foreach (range(1, $rows) as $row) {
        stored_class_names_connection()->table('stored_class_names_stub')->insert(['payload' => $row % 7 === 0 ? $foreign : $old]);
    }

    $rewritten = stored_class_name_rewriter()->forwardJson(stored_class_names_connection(), 'stored_class_names_stub', 'payload');
    $payloads = stored_class_names_in('stored_class_names_stub', 'payload');
    $expected = static fn (int $row): array => ['morph_types' => [$row % 7 === 0 ? 'Modules\\Blog\\Models\\Post' : 'Laraplate\\Core\\Models\\User']];

    // Compared decoded: a MySQL JSON column normalizes the text it stores.
    expect($rewritten->changed)->toBe(count(array_filter(range(1, $rows), static fn (int $row): bool => $row % 7 !== 0)))
        ->and(array_map(static fn (string $payload): array => json_decode($payload, true), $payloads))->toBe(array_map($expected, range(1, $rows)))
        // The last row of the first chunk, the first of the second, the last of the second and the first of the third.
        ->and([$payloads[$chunk - 1], $payloads[$chunk], $payloads[$chunk * 2 - 1], $payloads[$chunk * 2]])
        ->each->toContain('Laraplate');
});
