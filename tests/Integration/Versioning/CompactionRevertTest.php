<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Tests\Stubs\Versioning\CompactionStates;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocument;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocumentTranslation;
use Laraplate\Core\Versioning\AggregateAnchors;
use Laraplate\Core\Versioning\Exceptions\RevertRefusedException;
use Laraplate\Core\Versioning\HistoryCompactor;

/*
 * After a compaction at R no revision before R is a revert target (D46): the rows that rebuilt it were merged or
 * deleted. A revert to R or later still rebuilds the record as it was, columns and translations.
 */

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);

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
    Schema::dropIfExists(TranslatedDocumentTranslation::TABLE);
    Schema::dropIfExists(TranslatedDocument::TABLE);
});

/**
 * The example of D46: the root and its English translation changed in turn, compacted at the fifth revision.
 *
 * @return array{TranslatedDocument, list<int>, int, int}
 */
function compaction_revert_document(): array
{
    $document = TranslatedDocument::query()->create(['code' => 'one']);
    $before_cut = [(int) $document->currentRevision()];
    $document->setTranslation('en', ['title' => 'Hello', 'body' => 'Body']);
    $before_cut[] = (int) $document->currentRevision();
    $document->update(['code' => 'two']);
    $before_cut[] = (int) $document->currentRevision();
    $document->setTranslation('en', ['title' => 'Hello again']);
    $before_cut[] = (int) $document->currentRevision();
    $document->update(['code' => 'three']);
    $cut = (int) $document->currentRevision();
    $document->setTranslation('en', ['title' => 'Later']);
    $document->update(['code' => 'four']);

    return [$document, $before_cut, $cut, (int) $document->currentRevision()];
}

it('refuses a revert to any revision before the cut-off, and leaves the current revision where it was', function (): void {
    [$document, $before_cut, $cut, $current] = compaction_revert_document();

    app(HistoryCompactor::class)->compact($document, $cut);

    expect((int) $document->currentRevision())->toBe($current)
        ->and(app(AggregateAnchors::class)->compactedBefore($document))->toBe($cut);

    // A set the compaction kept (the anchor, a set holding a merged row) is refused as compacted; one it emptied and
    // deleted is no revision of the record any more.
    foreach ($before_cut as $revision) {
        $kept = VersionSet::query()->whereKey($revision)->exists();

        try {
            $document->revertToRevision($revision, $current);
            $this->fail('The revert to revision ' . $revision . ' was not refused.');
        } catch (RevertRefusedException $exception) {
            expect($exception->reason)->toBe($kept ? RevertRefusedException::COMPACTED : RevertRefusedException::NOT_A_REVISION_OF_THIS_RECORD);
        }
    }

    expect(fn () => $document->revertToRevision($before_cut[0], $current))
        ->toThrow(RevertRefusedException::class, 'The history before this revision was compacted.');

    expect($document->fresh()->code)->toBe('four');
});

it('reverts to the cut-off and to a later revision as the record was', function (): void {
    [$document, , $cut, $current] = compaction_revert_document();
    $states = CompactionStates::atEach($document, [$cut, $current]);

    app(HistoryCompactor::class)->compact($document, $cut);

    expect(CompactionStates::atEach($document, [$cut, $current]))->toBe($states);

    $document->revertToRevision($cut, $current);
    $english = TranslatedDocumentTranslation::query()->where('translated_document_id', $document->getKey())->where('locale', 'en')->firstOrFail();

    expect($document->fresh()->code)->toBe('three')
        ->and($english->title)->toBe('Hello again')
        ->and($english->body)->toBe('Body');
});

it('knows no cut-off for a record never compacted', function (): void {
    [$document] = compaction_revert_document();

    expect(app(AggregateAnchors::class)->compactedBefore($document))->toBeNull();
});
