<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;

uses(RefreshDatabase::class);

dataset('version_history_indexes', [
    'version sets by root table' => [CoreTables::VersionSets->value, 'core_versions_sets_root_table_ref_idx', ['root_table_ref']],
    'versions by change type and relation path' => [CoreTables::Versions->value, 'core_versions_change_type_relation_path_idx', ['change_type', 'relation_path']],
    'versions by creation time and id' => [CoreTables::Versions->value, 'core_versions_created_at_id_idx', ['created_at', 'id']],
]);

it('creates the version history index', function (string $table, string $index, array $columns): void {
    expect(Schema::hasIndex($table, $index))->toBeTrue();

    $indexed_columns = array_map(
        static fn (array $definition): array => $definition['columns'],
        Schema::getIndexes($table),
    );

    expect($indexed_columns)->toContain($columns);
})->with('version_history_indexes');
