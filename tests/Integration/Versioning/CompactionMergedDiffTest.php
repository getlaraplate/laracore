<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Enums\VersionCaptureQuality;
use Modules\Core\Enums\VersionChangeType;
use Modules\Core\Enums\VersionSetKind;
use Modules\Core\Enums\VersionStrategy;
use Modules\Core\Models\Version;
use Modules\Core\Models\VersionSet;
use Modules\Core\Tests\Stubs\Versioning\CompactionStates;
use Modules\Core\Tests\Stubs\Versioning\Relations\CoveredRelationRoot;
use Modules\Core\Tests\Stubs\Versioning\Relations\VersionedRelationRoot;
use Modules\Core\Tests\Stubs\Versioning\Relations\VersionedRelationSubject;
use Modules\Core\Tests\Stubs\Versioning\TranslatedDocument;
use Modules\Core\Tests\Stubs\Versioning\TranslatedDocumentTranslation;
use Modules\Core\Versioning\Exceptions\CompactionRefusedException;
use Modules\Core\Versioning\HistoryCompactor;
use Modules\Core\Versioning\VersionEpochs;

/*
 * The merged diff of a compaction at a cut-off R (D18, D64): the anchor stays whole, the sets before it go, and each
 * stream of the stretch between them keeps one row, its last up to R, rewritten with the merged change. The state
 * rebuilt at R and after it does not move.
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
 * @param  list<int>  $sets
 * @return list<int>
 */
function merged_diff_existing(array $sets): array
{
    return VersionSet::query()->whereKey($sets)->orderBy('id')->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
}

/**
 * The rows of one stream of the record between two revisions, in revision order.
 *
 * @param  array<string, int|string>|null  $subjectKey
 * @return list<Version>
 */
function merged_diff_rows(int $after, int $upTo, ?string $relationPath, ?array $subjectKey = null): array
{
    return Version::query()
        ->without('versionable')
        ->where('version_set_id', '>', $after)
        ->where('version_set_id', '<=', $upTo)
        ->when($relationPath === null, static fn (Builder $query): Builder => $query->whereNull('relation_path'), static fn (Builder $query): Builder => $query->where('relation_path', $relationPath))
        ->orderBy('version_set_id')
        ->orderBy('sequence')
        ->get()
        ->filter(static fn (Version $row): bool => $subjectKey === null || $row->subject_key === $subjectKey)
        ->values()
        ->all();
}

/**
 * A covered root whose links are part of a baseline set, then changed in every way a link can change before the cut-off,
 * and once more after it.
 *
 * @return array{CoveredRelationRoot, array<string, int>, array<string, int>}
 */
function merged_diff_linked_record(): array
{
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $sets = ['created' => (int) $root->currentRevision()];
    $subjects = [];

    foreach (['a', 'b', 'c', 'd'] as $name) {
        $subjects[$name] = (int) VersionedRelationSubject::query()->create(['name' => $name])->getKey();
    }

    $step = static function (string $name, Closure $write) use ($root, &$sets): void {
        $write();
        $sets[$name] = (int) $root->currentRevision();
    };

    $step('attach a', fn (): mixed => $root->categories()->attach($subjects['a'], ['position' => 1]));
    $step('attach b', fn (): mixed => $root->categories()->attach($subjects['b'], ['position' => 2]));
    // A set captured less than atomically makes the next atomic change carry a baseline: the anchor (D45 rule 1).
    VersionSet::query()->whereKey($sets['attach b'])->toBase()->update(['capture' => VersionCaptureQuality::BestEffort->value]);
    $step('baseline', fn (): mixed => $root->update(['title' => 'Base']));
    $step('move a', fn (): mixed => $root->categories()->updateExistingPivot($subjects['a'], ['position' => 5]));
    $step('attach c', fn (): mixed => $root->categories()->attach($subjects['c'], ['position' => 3]));
    $step('attach d', fn (): mixed => $root->categories()->attach($subjects['d'], ['position' => 4]));
    $step('detach d', fn (): mixed => $root->categories()->detach($subjects['d']));
    $step('detach b', fn (): mixed => $root->categories()->detach($subjects['b']));
    $step('cut', fn (): mixed => $root->update(['title' => 'Cut']));
    $step('later', fn (): mixed => $root->categories()->attach($subjects['d'], ['position' => 6]));

    return [$root, $sets, $subjects];
}

it('merges the root columns of the stretch into one row at the cut-off and deletes the sets it emptied', function (): void {
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $sets = [(int) $root->currentRevision()];

    foreach ([['title' => 'First'], ['subtitle' => 'Sub'], ['title' => 'Third'], ['title' => 'Fourth'], ['subtitle' => 'Sub 5']] as $change) {
        $root->update($change);
        $sets[] = (int) $root->currentRevision();
    }

    [$created, $first, $second, $cut, $fourth, $fifth] = $sets;
    $later_rows = Version::query()->without('versionable')->whereIn('version_set_id', [$fourth, $fifth])->orderBy('id')->get(['id', 'contents', 'original_contents', 'compacted_at'])->toArray();
    $states = CompactionStates::atEach($root, [$cut, $fourth, $fifth]);

    $report = app(HistoryCompactor::class)->compact($root, $cut);
    $merged = merged_diff_rows($created, $cut, null);

    expect(merged_diff_existing($sets))->toBe([$created, $cut, $fourth, $fifth])
        ->and($merged)->toHaveCount(1)
        ->and($merged[0]->version_set_id)->toBe($cut)
        ->and($merged[0]->getStoredVersionStrategy())->toBe(VersionStrategy::DIFF)
        ->and($merged[0]->contents)->toMatchArray(['title' => 'Third', 'subtitle' => 'Sub'])
        ->and($merged[0]->original_contents)->toMatchArray(['title' => 'Created', 'subtitle' => null])
        ->and($merged[0]->compacted_at)->not->toBeNull()
        ->and(Version::query()->without('versionable')->whereIn('version_set_id', [$fourth, $fifth])->orderBy('id')->get(['id', 'contents', 'original_contents', 'compacted_at'])->toArray())->toBe($later_rows)
        ->and(CompactionStates::atEach($root, [$cut, $fourth, $fifth]))->toBe($states)
        ->and($report->setsRemoved)->toBe(2)
        ->and($report->rowsRemoved)->toBe(2)
        ->and($report->rowsRewritten)->toBe(1)
        ->and((int) $root->currentRevision())->toBe($fifth)
        ->and($first)->toBeLessThan($second);
});

it('keeps one row per link: merged, created, gone with its removal, or none when it came and went', function (): void {
    [$root, $sets, $subjects] = merged_diff_linked_record();
    $states = CompactionStates::atEach($root, [$sets['cut'], $sets['later']]);

    expect(VersionSet::query()->findOrFail($sets['baseline'])->kind)->toBe(VersionSetKind::Baseline);

    app(HistoryCompactor::class)->compact($root, $sets['cut']);
    $rows_of = static fn (string $name): array => merged_diff_rows($sets['baseline'], $sets['cut'], 'categories', ['id' => $subjects[$name]]);

    expect($rows_of('a'))->toHaveCount(1)
        ->and($rows_of('a')[0]->contents)->toBe(['position' => 5])
        ->and($rows_of('a')[0]->compacted_at)->not->toBeNull()
        ->and($rows_of('c'))->toHaveCount(1)
        ->and($rows_of('c')[0]->change_type)->toBe(VersionChangeType::Created)
        ->and($rows_of('c')[0]->contents)->toBe(['position' => 3])
        ->and($rows_of('d'))->toBe([])
        ->and($rows_of('b'))->toHaveCount(1)
        ->and($rows_of('b')[0]->change_type)->toBe(VersionChangeType::Deleted)
        ->and(merged_diff_existing([$sets['created'], $sets['attach a'], $sets['attach b']]))->toBe([])
        ->and(merged_diff_existing([$sets['baseline'], $sets['cut'], $sets['later']]))->toBe([$sets['baseline'], $sets['cut'], $sets['later']])
        ->and(CompactionStates::atEach($root, [$sets['cut'], $sets['later']]))->toBe($states);
});

it('keeps one row per locale: merged, created, gone with its removal, or none when it came and went', function (): void {
    $document = TranslatedDocument::query()->create(['code' => 'first']);
    $created = (int) $document->currentRevision();
    $document->setTranslation('fr', ['title' => 'Bonjour', 'body' => 'Corps']);
    $document->setTranslation('en', ['title' => 'Hello', 'body' => 'Body']);
    VersionSet::query()->whereKey((int) $document->currentRevision())->toBase()->update(['capture' => VersionCaptureQuality::BestEffort->value]);
    $document->update(['code' => 'base']);
    $baseline = (int) $document->currentRevision();
    $document->setTranslation('en', ['title' => 'Hello again']);
    $document->setTranslation('de', ['title' => 'Hallo', 'body' => 'Text']);
    $document->setTranslation('it', ['title' => 'Ciao', 'body' => 'Corpo']);

    foreach (['it', 'fr'] as $locale) {
        $translation = $document->translations()->where('locale', $locale)->firstOrFail();
        $translation->recordOnHistoryOf($document);
        $translation->delete();
    }

    $document->update(['code' => 'cut']);
    $cut = (int) $document->currentRevision();
    $document->setTranslation('en', ['title' => 'Later']);
    $later = (int) $document->currentRevision();
    $states = CompactionStates::atEach($document, [$cut, $later]);

    expect(VersionSet::query()->findOrFail($baseline)->kind)->toBe(VersionSetKind::Baseline);

    app(HistoryCompactor::class)->compact($document, $cut);
    $rows_of = static fn (string $locale): array => merged_diff_rows($baseline, $cut, 'translations', ['locale' => $locale]);

    expect($rows_of('en'))->toHaveCount(1)
        ->and($rows_of('en')[0]->getStoredVersionStrategy())->toBe(VersionStrategy::DIFF)
        ->and($rows_of('en')[0]->contents)->toMatchArray(['title' => 'Hello again'])
        ->and($rows_of('en')[0]->original_contents)->toMatchArray(['title' => 'Hello'])
        ->and($rows_of('de'))->toHaveCount(1)
        ->and($rows_of('de')[0]->change_type)->toBe(VersionChangeType::Created)
        ->and($rows_of('de')[0]->getStoredVersionStrategy())->toBe(VersionStrategy::SNAPSHOT)
        ->and($rows_of('de')[0]->contents)->toMatchArray(['title' => 'Hallo', 'body' => 'Text'])
        ->and($rows_of('it'))->toBe([])
        ->and($rows_of('fr'))->toHaveCount(1)
        ->and($rows_of('fr')[0]->change_type)->toBe(VersionChangeType::Deleted)
        ->and(VersionSet::query()->whereKey($created)->exists())->toBeFalse()
        ->and(CompactionStates::atEach($document, [$cut, $later]))->toBe($states);
});

it('keeps in set R the removal of a link that came and went inside the stretch, so the cut-off survives', function (): void {
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $created = (int) $root->currentRevision();
    $subject = (int) VersionedRelationSubject::query()->create(['name' => 'a'])->getKey();
    $root->categories()->attach($subject, ['position' => 1]);
    $attached = (int) $root->currentRevision();
    $root->categories()->detach($subject);
    $cut = (int) $root->currentRevision();

    app(HistoryCompactor::class)->compact($root, $cut);
    $rows = merged_diff_rows($created, $cut, 'categories');

    expect(VersionSet::query()->whereKey($attached)->exists())->toBeFalse()
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]->version_set_id)->toBe($cut)
        ->and($rows[0]->change_type)->toBe(VersionChangeType::Deleted)
        ->and($rows[0]->compacted_at)->not->toBeNull()
        ->and((int) $root->currentRevision())->toBe($cut);
});

it('leaves a null link on a revert set that pointed at a set the compaction deleted (D58)', function (): void {
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $root->update(['title' => 'First']);
    $first = (int) $root->currentRevision();
    $root->update(['title' => 'Second']);
    $cut = (int) $root->currentRevision();
    $revert = (int) $root->revertToRevision($first, $cut)->revision;
    $states = CompactionStates::atEach($root, [$cut, $revert]);

    app(HistoryCompactor::class)->compact($root, $cut);

    expect(VersionSet::query()->whereKey($first)->exists())->toBeFalse()
        ->and(VersionSet::query()->findOrFail($revert)->reverted_from_set_id)->toBeNull()
        ->and($root->fresh()->title)->toBe('First')
        ->and(CompactionStates::atEach($root, [$cut, $revert]))->toBe($states);
});

it('keeps the states identical when a record is compacted a second time at a later cut-off', function (): void {
    [$root, $sets] = merged_diff_linked_record();
    $states = CompactionStates::atEach($root, [$sets['cut'], $sets['later']]);

    app(HistoryCompactor::class)->compact($root, $sets['attach d']);
    app(HistoryCompactor::class)->compact($root, $sets['cut']);

    expect(CompactionStates::atEach($root, [$sets['cut'], $sets['later']]))->toBe($states);
});

it('writes nothing when the planner refuses', function (): void {
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $root->update(['title' => 'First']);
    $first = (int) $root->currentRevision();
    $root->update(['title' => 'Second']);
    VersionSet::query()->whereKey($first)->toBase()->update(['capture' => VersionCaptureQuality::BestEffort->value]);
    $counts = [Version::query()->count(), VersionSet::query()->count()];

    expect(fn () => app(HistoryCompactor::class)->compact($root, (int) $root->currentRevision()))
        ->toThrow(CompactionRefusedException::class)
        ->and([Version::query()->count(), VersionSet::query()->count()])->toBe($counts)
        ->and(Version::query()->whereNotNull('compacted_at')->exists())->toBeFalse();
});

it('changes nothing when the cut-off is the anchor and nothing comes before it', function (): void {
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $created = (int) $root->currentRevision();
    $root->update(['title' => 'First']);

    $report = app(HistoryCompactor::class)->compact($root, $created);

    expect($report->changedNothing())->toBeTrue()
        ->and(Version::query()->whereNotNull('compacted_at')->exists())->toBeFalse();
});
