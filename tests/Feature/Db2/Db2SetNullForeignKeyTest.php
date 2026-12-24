<?php

declare(strict_types=1);

use App\Casts\EntityType;
use App\Models\Pivot\Presettable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Support\Db2Drivers;
use Laraplate\Core\Tests\Support\AppDynamicEntities;

/*
| The taxonomy parent key is a plain nullOnDelete(). Db2 for LUW refuses it (SQL20255N: a self-referencing SET NULL
| key on a table that a delete cascades into), so the laravel-db2 driver emulates it: the key is created NOT ENFORCED
| and three triggers set the children to null and refuse an orphan with SQLSTATE 7F503. Every other server keeps the
| real key. These tests hold the behaviour on a real database; in the default suite they run on SQLite.
*/

beforeEach(function (): void {
    $preset = AppDynamicEntities::preset(EntityType::Authors);
    $presettable = Presettable::query()->where('preset_id', $preset->id)->latest('version')->firstOrFail();

    /**
     * Inserts a bare taxonomy row of the authors preset and returns its key.
     */
    $this->addTaxonomy = static fn (?int $parentId): int => (int) DB::table(CoreTables::Taxonomies->value)->insertGetId([
        'entity_id' => (int) $preset->entity_id,
        'presettable_id' => (int) $presettable->id,
        'parent_id' => $parentId,
    ]);
});

it('sets the parent of the children to null when their parent taxonomy is deleted', function (): void {
    $parent = ($this->addTaxonomy)(null);
    $child = ($this->addTaxonomy)($parent);
    $grandchild = ($this->addTaxonomy)($child);

    DB::table(CoreTables::Taxonomies->value)->where('id', $parent)->delete();

    $parents = DB::table(CoreTables::Taxonomies->value)
        ->whereIn('id', [$child, $grandchild])
        ->orderBy('id')
        ->pluck('parent_id')
        ->map(static fn (int|string|null $parent_id): ?int => $parent_id === null ? null : (int) $parent_id)
        ->all();

    expect($parents)->toBe([null, $child]);
})->group('db2');

it('refuses a taxonomy whose parent does not exist', function (): void {
    $driver = DB::connection()->getDriverName();
    $missing_parent = ($this->addTaxonomy)(null) + 1_000_000;

    try {
        ($this->addTaxonomy)($missing_parent);
        $this->fail('A taxonomy with a missing parent was inserted.');
    } catch (QueryException $exception) {
        $sql_state = (string) ($exception->errorInfo[0] ?? $exception->getCode());
    }

    match (true) {
        Db2Drivers::isLuw($driver) => expect($sql_state)->toBe('7F503'),
        Db2Drivers::isIbmi($driver) => expect($sql_state)->toBe('23503'),
        default => expect($sql_state)->toStartWith('23'),
    };

    expect(DB::table(CoreTables::Taxonomies->value)->where('parent_id', $missing_parent)->exists())->toBeFalse();
})->group('db2');

it('keeps the emulated taxonomy parent key and its valid triggers in the Db2 LUW catalog', function (): void {
    $connection = DB::connection();

    if (! Db2Drivers::isLuw($connection->getDriverName())) {
        $this->markTestSkipped('Reads the Db2 for LUW SYSCAT catalog.');
    }

    $schema = mb_strtoupper((string) $connection->getConfig('schema'));
    $key = mb_strtoupper(CoreTables::Taxonomies->value . '_parent_id_FK');

    $enforced = $connection->scalar(
        'select enforced from syscat.tabconst where tabschema = ? and constname = ?',
        [$schema, $key],
    );
    $triggers = array_map(
        static fn (object $row): string => mb_trim((string) $row->trigname) . ':' . mb_trim((string) $row->valid),
        $connection->select(
            'select trigname, valid from syscat.triggers where trigschema = ? and trigname in (?, ?, ?) order by trigname',
            [$schema, $key . '_SN_DEL', $key . '_SN_INS', $key . '_SN_UPD'],
        ),
    );

    expect(mb_trim((string) $enforced))->toBe('N')
        ->and($triggers)->toBe([$key . '_SN_DEL:Y', $key . '_SN_INS:Y', $key . '_SN_UPD:Y']);
})->group('db2');
