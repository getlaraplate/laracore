<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Tests\Stubs\Versioning\CompactionScenarios;
use Laraplate\Core\Tests\Stubs\Versioning\CompactionStates;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationRoot;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationSubject;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocument;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocumentTranslation;
use Laraplate\Core\Versioning\Exceptions\RevertRefusedException;
use Laraplate\Core\Versioning\HistoryCompactor;
use Laraplate\Core\Versioning\VersionEpochs;

/*
 * The snapshot rewrite of a compaction at R (D18, D64): set R becomes the image of the record as of R, stored as a
 * baseline, the record's new anchor; every set before it goes, the original values with them. The state rebuilt at R
 * and after it does not move.
 */

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);

    Schema::create(VersionedRelationRoot::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('subtitle')->nullable();
        $table->timestamps();
    });
    Schema::create(VersionedRelationSubject::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });
    Schema::create(VersionedRelationRoot::PIVOT_TABLE, function (Blueprint $table): void {
        $table->unsignedBigInteger('root_id');
        $table->unsignedBigInteger('subject_id');
        $table->unsignedInteger('position')->default(0);
    });
    Schema::create(TranslatedDocument::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('code')->nullable();
        $table->unsignedInteger('lock_version')->default(1);
        $table->timestamps();
    });
    Schema::create(TranslatedDocumentTranslation::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->foreignId('translated_document_id')->constrained(TranslatedDocument::TABLE)->cascadeOnDelete();
        $table->string('locale');
        $table->string('title')->nullable();
        $table->string('body')->nullable();
        $table->timestamps();
    });
});

afterEach(function (): void {
    app(VersionEpochs::class)->flush();
    Schema::dropIfExists(TranslatedDocumentTranslation::TABLE);
    Schema::dropIfExists(TranslatedDocument::TABLE);
    Schema::dropIfExists(VersionedRelationRoot::PIVOT_TABLE);
    Schema::dropIfExists(VersionedRelationSubject::TABLE);
    Schema::dropIfExists(VersionedRelationRoot::TABLE);
});

/**
 * The rows of a set, in their order.
 *
 * @return list<Version>
 */
function snapshot_rewrite_rows(int $set): array
{
    return Version::query()->without('versionable')->where('version_set_id', $set)->orderBy('sequence')->get()->all();
}

it('rewrites set R as the image of the record with its links, stored as a baseline, and deletes every set before it', function (): void {
    [$root, $sets, $subjects] = CompactionScenarios::linkedRecord();
    $states = CompactionStates::atEach($root, [$sets['cut'], $sets['later']]);
    $first_sequence = snapshot_rewrite_rows($sets['cut'])[0]->sequence;

    $report = app(HistoryCompactor::class)->compact($root, $sets['cut'], snapshot: true);
    $rows = snapshot_rewrite_rows($sets['cut']);
    $cut = VersionSet::query()->findOrFail($sets['cut']);

    expect(VersionSet::query()->whereKey(array_values($sets))->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all())
        ->toBe([$sets['cut'], $sets['later']])
        ->and($cut->kind)->toBe(VersionSetKind::Baseline)
        ->and($cut->baseline_from_sequence)->toBeNull()
        ->and(array_map(static fn (Version $row): array => [$row->relation_path, $row->subject_key, $row->change_type, $row->getStoredVersionStrategy()], $rows))->toBe([
            [null, null, VersionChangeType::Updated, VersionStrategy::SNAPSHOT],
            ['categories', ['id' => $subjects['a']], VersionChangeType::Created, VersionStrategy::SNAPSHOT],
            ['categories', ['id' => $subjects['c']], VersionChangeType::Created, VersionStrategy::SNAPSHOT],
        ])
        ->and($rows[0]->sequence)->toBe($first_sequence)
        ->and($rows[0]->contents)->toMatchArray(['title' => 'Cut'])
        ->and($rows[1]->contents)->toBe(['position' => 5])
        ->and(array_filter($rows, static fn (Version $row): bool => $row->compacted_at === null || $row->original_contents !== []))->toBe([])
        ->and($report->rowsRewritten)->toBe(3)
        ->and(CompactionStates::atEach($root, [$sets['cut'], $sets['later']]))->toBe($states);
});

it('rewrites set R as the image of the record with its translations, and keeps no original value before R', function (): void {
    [$document, $sets] = CompactionScenarios::translatedDocument();
    $states = CompactionStates::atEach($document, [$sets['cut'], $sets['later']]);

    app(HistoryCompactor::class)->compact($document, $sets['cut'], snapshot: true);
    $rows = snapshot_rewrite_rows($sets['cut']);
    $locales = array_map(static fn (Version $row): ?string => $row->relation_path === null ? null : $row->subject_key['locale'], $rows);

    // The locales in the order the history first met them: en in the anchor, de after it.
    expect($locales)->toBe([null, 'en', 'de'])
        ->and($rows[1]->contents)->toMatchArray(['title' => 'Hello again', 'body' => 'Body'])
        ->and(Version::query()->without('versionable')->where('versionable_id', $document->getKey())->where('version_set_id', '<', $sets['cut'])->exists())->toBeFalse()
        ->and(CompactionStates::atEach($document, [$sets['cut'], $sets['later']]))->toBe($states);
});

it('allows a revert to R and to a later revision, none before it', function (): void {
    [$root, $sets] = CompactionScenarios::linkedRecord();
    $current = (int) $root->currentRevision();

    app(HistoryCompactor::class)->compact($root, $sets['cut'], snapshot: true);

    expect(fn () => $root->revertToRevision($sets['baseline'], $current))->toThrow(RevertRefusedException::class);

    $root->revertToRevision($sets['cut'], $current);

    expect($root->fresh()->title)->toBe('Cut')
        ->and($root->categories()->orderBy('position')->pluck('name')->all())->toBe(['c', 'a']);
});
