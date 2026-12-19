<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;

/**
 * @return list<list<string>>
 */
function indexedColumnsOf(string $table): array
{
    return array_map(
        static fn (array $index): array => $index['columns'],
        Schema::getIndexes($table),
    );
}

it('indexes embeddings by model key for the per-model sweeps', function (): void {
    expect(indexedColumnsOf(CoreTables::ModelEmbeddings->value))->toContain(['model_key']);
});

it('indexes the media content hash column', function (): void {
    expect(Schema::hasColumn(CoreTables::Media->value, 'content_hash'))->toBeTrue()
        ->and(indexedColumnsOf(CoreTables::Media->value))->toContain(['content_hash']);
});
