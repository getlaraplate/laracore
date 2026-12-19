<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Versioning;

use Closure;
use Laraplate\Core\Enums\VersionCaptureQuality;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\CoveredRelationRoot;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationSubject;

/**
 * Histories a compaction is tried on: a record whose links or translations are part of a baseline set, then changed in
 * every way before the cut-off, and once more after it. The tables are the test's own.
 */
final class CompactionScenarios
{
    /**
     * Links a, b in the anchor; then a moved, c added, d added and removed, b removed, the title changed at the cut-off,
     * d added again after it.
     *
     * @return array{CoveredRelationRoot, array<string, int>, array<string, int>} the record, the revision of each step, the linked keys
     */
    public static function linkedRecord(): array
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

        $step('attach a', static fn (): mixed => $root->categories()->attach($subjects['a'], ['position' => 1]));
        $step('attach b', static fn (): mixed => $root->categories()->attach($subjects['b'], ['position' => 2]));
        self::makeNextChangeABaseline($sets['attach b']);
        $step('baseline', static fn (): mixed => $root->update(['title' => 'Base']));
        $step('move a', static fn (): mixed => $root->categories()->updateExistingPivot($subjects['a'], ['position' => 5]));
        $step('attach c', static fn (): mixed => $root->categories()->attach($subjects['c'], ['position' => 3]));
        $step('attach d', static fn (): mixed => $root->categories()->attach($subjects['d'], ['position' => 4]));
        $step('detach d', static fn (): mixed => $root->categories()->detach($subjects['d']));
        $step('detach b', static fn (): mixed => $root->categories()->detach($subjects['b']));
        $step('cut', static fn (): mixed => $root->update(['title' => 'Cut']));
        $step('later', static fn (): mixed => $root->categories()->attach($subjects['d'], ['position' => 6]));

        return [$root, $sets, $subjects];
    }

    /**
     * Locales fr, en in the anchor; then en changed, de added, it added and removed, fr removed, the code changed at
     * the cut-off, en changed again after it.
     *
     * @return array{TranslatedDocument, array<string, int>} the record, the revision of each step
     */
    public static function translatedDocument(): array
    {
        $document = TranslatedDocument::query()->create(['code' => 'first']);
        $sets = ['created' => (int) $document->currentRevision()];

        $step = static function (string $name, Closure $write) use ($document, &$sets): void {
            $write();
            $sets[$name] = (int) $document->currentRevision();
        };

        $step('add fr', static fn (): mixed => $document->setTranslation('fr', ['title' => 'Bonjour', 'body' => 'Corps']));
        $step('add en', static fn (): mixed => $document->setTranslation('en', ['title' => 'Hello', 'body' => 'Body']));
        self::makeNextChangeABaseline($sets['add en']);
        $step('baseline', static fn (): mixed => $document->update(['code' => 'base']));
        $step('change en', static fn (): mixed => $document->setTranslation('en', ['title' => 'Hello again']));
        $step('add de', static fn (): mixed => $document->setTranslation('de', ['title' => 'Hallo', 'body' => 'Text']));
        $step('add it', static fn (): mixed => $document->setTranslation('it', ['title' => 'Ciao', 'body' => 'Corpo']));

        foreach (['it', 'fr'] as $locale) {
            $step('remove ' . $locale, static function () use ($document, $locale): void {
                // Through the record, as its own write path does: a copy of the owner would leave its lock version behind.
                $translation = $document->translations()->where('locale', $locale)->firstOrFail();
                $translation->recordOnHistoryOf($document);
                $translation->delete();
            });
        }

        $step('cut', static fn (): mixed => $document->update(['code' => 'cut']));
        $step('later', static fn (): mixed => $document->setTranslation('en', ['title' => 'Later']));

        return [$document, $sets];
    }

    /**
     * A set captured less than atomically makes the record's next atomic change carry a baseline (D45 rule 1).
     */
    private static function makeNextChangeABaseline(int $set): void
    {
        VersionSet::query()->whereKey($set)->toBase()->update(['capture' => VersionCaptureQuality::BestEffort->value]);
    }
}
