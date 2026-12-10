<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Modules\Core\Enums\CoreTables;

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

it('re-runs the index migrations safely and rolls the media column back', function (): void {
    $embeddings = require base_path('Modules/Core/database/migrations/2026_12_10_000400_add_model_embeddings_model_key_index.php');
    $media = require base_path('Modules/Core/database/migrations/2026_12_10_000500_add_media_content_hash_column.php');

    $embeddings->up();
    $media->up();

    expect(indexedColumnsOf(CoreTables::ModelEmbeddings->value))->toContain(['model_key'])
        ->and(indexedColumnsOf(CoreTables::Media->value))->toContain(['content_hash']);

    $media->down();

    expect(Schema::hasColumn(CoreTables::Media->value, 'content_hash'))->toBeFalse();

    $media->up();

    expect(Schema::hasColumn(CoreTables::Media->value, 'content_hash'))->toBeTrue();
});
