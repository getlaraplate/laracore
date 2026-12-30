<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\SqlServer\ForeignKeyEmulation;
use Laraplate\Core\Exceptions\SqlServerTransactionLostException;

/*
 * A migration declares `cascadeOnDelete()` and `nullOnDelete()` and every engine must honour them. SQL Server refuses
 * the key that gives a table a second cascading path (error 1785), as the leaves have here through the root and
 * through the branch, and a self-referencing key: Core emulates those two with a disabled key and triggers.
 */

uses()->group('engines');

const CASCADING_KEYS_ROOTS = 'cascading_keys_roots';
const CASCADING_KEYS_BRANCHES = 'cascading_keys_branches';
const CASCADING_KEYS_LEAVES = 'cascading_keys_leaves';

function dropCascadingKeysTables(): void
{
    Schema::dropIfExists(CASCADING_KEYS_LEAVES);
    Schema::dropIfExists(CASCADING_KEYS_BRANCHES);
    Schema::dropIfExists(CASCADING_KEYS_ROOTS);
}

/**
 * @return array<string, bool> Whether each foreign key of the leaves is disabled, by name.
 */
function cascadingKeysDisabled(): array
{
    return array_map(boolval(...), DB::table('sys.foreign_keys')
        ->whereRaw('parent_object_id = object_id(?)', [CASCADING_KEYS_LEAVES])
        ->orderBy('name')
        ->pluck('is_disabled', 'name')
        ->all());
}

/**
 * @return list<string> The enabled triggers of the leaves' keys.
 */
function cascadingKeysTriggers(): array
{
    return DB::table('sys.triggers')->where('name', 'like', 'ck_leaves%')->where('is_disabled', 0)->orderBy('name')->pluck('name')->all();
}

/**
 * Creates the tables with one root and one branch. Called by each test and not before it: a DDL statement commits
 * on MySQL and Oracle, which makes the next test migrate the whole schema again.
 *
 * @return array{root: int, branch: int, add: Closure(?int, ?int): int} `add` inserts a leaf of the root and returns its key.
 */
function createCascadingKeysTables(): array
{
    dropCascadingKeysTables();

    Schema::create(CASCADING_KEYS_ROOTS, static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    Schema::create(CASCADING_KEYS_BRANCHES, static function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('root_id');
        $table->foreign('root_id', 'ck_branches_root')->references('id')->on(CASCADING_KEYS_ROOTS)->cascadeOnDelete();
    });
    Schema::create(CASCADING_KEYS_LEAVES, static function (Blueprint $table): void {
        $table->id();
        $table->unsignedBigInteger('root_id');
        $table->unsignedBigInteger('branch_id')->nullable();
        $table->unsignedBigInteger('previous_id')->nullable();
        $table->foreign('root_id', 'ck_leaves_root')->references('id')->on(CASCADING_KEYS_ROOTS)->cascadeOnDelete();
        $table->foreign('branch_id', 'ck_leaves_branch')->references('id')->on(CASCADING_KEYS_BRANCHES)->cascadeOnDelete();
        $table->foreign('previous_id', 'ck_leaves_previous')->references('id')->on(CASCADING_KEYS_LEAVES)->nullOnDelete();
    });

    $root = (int) DB::table(CASCADING_KEYS_ROOTS)->insertGetId(['name' => 'root']);
    $branch = (int) DB::table(CASCADING_KEYS_BRANCHES)->insertGetId(['root_id' => $root]);

    return [
        'root' => $root,
        'branch' => $branch,
        'add' => static fn (?int $branch_id, ?int $previous_id = null): int => (int) DB::table(CASCADING_KEYS_LEAVES)->insertGetId([
            'root_id' => $root,
            'branch_id' => $branch_id,
            'previous_id' => $previous_id,
        ]),
    ];
}

afterEach(function (): void {
    if (Schema::hasTable(CASCADING_KEYS_ROOTS)) {
        dropCascadingKeysTables();
    }
});

it('honours every cascading key, on a second path and on the table itself', function (): void {
    ['root' => $root, 'branch' => $branch, 'add' => $add] = createCascadingKeysTables();

    // Set null on the table itself.
    $first = $add(null);
    $second = $add(null, $first);
    $third = $add($branch, $second);

    DB::table(CASCADING_KEYS_LEAVES)->where('id', $first)->delete();

    $previous = DB::table(CASCADING_KEYS_LEAVES)
        ->orderBy('id')
        ->pluck('previous_id', 'id')
        ->map(static fn (int|string|null $id): ?int => $id === null ? null : (int) $id)
        ->all();

    expect($previous)->toBe([$second => null, $third => $second]);

    // Cascade through the branch, the second path: the leaves of no branch stay.
    expect(DB::table(CASCADING_KEYS_BRANCHES)->where('id', $branch)->delete())->toBe(1)
        ->and(DB::table(CASCADING_KEYS_LEAVES)->pluck('id')->map(intval(...))->all())->toBe([$second]);

    // Cascade from the root, which reaches the leaves by both paths.
    $add((int) DB::table(CASCADING_KEYS_BRANCHES)->insertGetId(['root_id' => $root]));
    DB::table(CASCADING_KEYS_ROOTS)->where('id', $root)->delete();

    expect(DB::table(CASCADING_KEYS_BRANCHES)->count())->toBe(0)
        ->and(DB::table(CASCADING_KEYS_LEAVES)->count())->toBe(0);
});

it('keeps the emulated keys disabled and their triggers in step with the schema on SQL Server', function (): void {
    if (DB::getDriverName() !== 'sqlsrv') {
        $this->markTestSkipped('Reads the SQL Server catalog.');
    }

    ['branch' => $branch] = createCascadingKeysTables();

    $emulated = ['ck_leaves_branch' => true, 'ck_leaves_previous' => true, 'ck_leaves_root' => false];
    $triggers = ['ck_leaves_branch_ad', 'ck_leaves_branch_ck', 'ck_leaves_previous_ad', 'ck_leaves_previous_ck'];

    expect(cascadingKeysDisabled())->toBe($emulated)
        ->and(cascadingKeysTriggers())->toBe($triggers);

    Schema::withoutForeignKeyConstraints(static fn (): bool => true);

    expect(cascadingKeysDisabled())->toBe($emulated);

    Schema::table(CASCADING_KEYS_LEAVES, static function (Blueprint $table): void {
        $table->dropForeign('ck_leaves_branch');
    });

    expect(cascadingKeysTriggers())->toBe(['ck_leaves_previous_ad', 'ck_leaves_previous_ck']);

    Schema::drop(CASCADING_KEYS_LEAVES);

    expect(cascadingKeysTriggers())->toBe([])
        ->and(DB::table(CASCADING_KEYS_BRANCHES)->where('id', $branch)->delete())->toBe(1);
});

it('refuses a child whose parent does not exist', function (): void {
    ['branch' => $branch, 'add' => $add] = createCascadingKeysTables();
    $missing = $branch + 1_000_000;

    try {
        // A savepoint keeps the test's transaction usable on PostgreSQL. MySQL has none open: creating the tables committed it.
        DB::getPdo()->inTransaction() ? DB::transaction(static fn (): int => $add($missing)) : $add($missing);
        $this->fail('A leaf with a missing branch was inserted.');
    } catch (QueryException $exception) {
        $error = $exception->errorInfo[1] ?? null;
    }

    if (DB::getDriverName() === 'sqlsrv') {
        // The trigger rolled everything back, the transaction of the test included: nothing may run until it is closed.
        expect($error)->toBe(ForeignKeyEmulation::ERROR_NUMBER)
            ->and(static fn (): int => DB::table(CASCADING_KEYS_ROOTS)->count())->toThrow(SqlServerTransactionLostException::class);

        DB::rollBack(0);

        expect(Schema::hasTable(CASCADING_KEYS_LEAVES))->toBeFalse();

        return;
    }

    expect(DB::table(CASCADING_KEYS_LEAVES)->count())->toBe(0);
});
