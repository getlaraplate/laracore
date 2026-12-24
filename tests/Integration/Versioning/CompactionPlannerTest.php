<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\VersionCaptureQuality;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\CoveredRelationRoot;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationRoot;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationSubject;
use Laraplate\Core\Versioning\CompactionPlanner;
use Laraplate\Core\Versioning\Exceptions\CompactionRefusedException;
use Laraplate\Core\Versioning\VersionEpochs;

/*
 * The preflight of a compaction (D18): the anchor kept whole is the record's latest atomic baseline at or before the
 * cut-off, the sets before it go, the stretch after it up to the cut-off is merged. A stretch captured less than
 * atomically (D59) or across a schema change is refused; so is a cut-off of another record or a record deleted for good.
 */

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);

    Schema::create(VersionedRelationRoot::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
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
});

afterEach(function (): void {
    app(VersionEpochs::class)->flush();
    Schema::dropIfExists(VersionedRelationRoot::PIVOT_TABLE);
    Schema::dropIfExists(VersionedRelationSubject::TABLE);
    Schema::dropIfExists(VersionedRelationRoot::TABLE);
});

/**
 * A record renamed once per title, the revision of each write in order, its creation first.
 *
 * @param  list<string>  $titles
 * @return array{CoveredRelationRoot, list<int>}
 */
function compaction_planner_record(array $titles): array
{
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $revisions = [(int) $root->currentRevision()];

    foreach ($titles as $title) {
        $root->update(['title' => $title]);
        $revisions[] = (int) $root->currentRevision();
    }

    return [$root, $revisions];
}

function compaction_planner_mark(int $set, VersionCaptureQuality $capture): void
{
    VersionSet::query()->whereKey($set)->toBase()->update(['capture' => $capture->value]);
}

it('keeps the latest atomic baseline as the anchor, the sets before it go and the stretch after it is merged', function (): void {
    [$root, [$created, $first]] = compaction_planner_record(['First']);
    // A set captured less than atomically makes the next atomic change carry a baseline (D45 rule 1).
    compaction_planner_mark($first, VersionCaptureQuality::BestEffort);
    $more = [];

    foreach (['Second', 'Third', 'Fourth'] as $title) {
        $root->update(['title' => $title]);
        $more[] = (int) $root->currentRevision();
    }

    [$baseline, $third, $fourth] = $more;

    expect(VersionSet::query()->findOrFail($baseline)->kind)->toBe(VersionSetKind::Baseline);

    $plan = app(CompactionPlanner::class)->plan($root, $fourth);

    expect($plan->cutoff)->toBe($fourth)
        ->and($plan->anchor)->toBe($baseline)
        ->and($plan->setsBeforeAnchor)->toBe([$created, $first])
        ->and($plan->stretch)->toBe([$third, $fourth])
        ->and($plan->isEmpty())->toBeFalse();
});

it('takes the creation as the anchor of a record with no later baseline', function (): void {
    [$root, [$created, $first, $second, $third]] = compaction_planner_record(['First', 'Second', 'Third']);

    $plan = app(CompactionPlanner::class)->plan($root, $second);

    expect($plan->anchor)->toBe($created)
        ->and($plan->setsBeforeAnchor)->toBe([])
        ->and($plan->stretch)->toBe([$first, $second])
        ->and($third)->toBeGreaterThan($second);
});

it('gives an empty plan when the cut-off is the anchor and nothing comes before it', function (): void {
    [$root, [$created]] = compaction_planner_record(['First']);

    expect(app(CompactionPlanner::class)->plan($root, $created)->isEmpty())->toBeTrue();
});

it('refuses a stretch holding a set captured less than atomically, naming it (D59)', function (): void {
    [$root, [, $first, $second, $third]] = compaction_planner_record(['First', 'Second', 'Third']);
    compaction_planner_mark($second, VersionCaptureQuality::BestEffort);

    try {
        app(CompactionPlanner::class)->plan($root, $second);
        $this->fail('The plan was not refused.');
    } catch (CompactionRefusedException $exception) {
        expect($exception->reason)->toBe(CompactionRefusedException::NOT_ATOMIC)
            ->and($exception->sets)->toBe([$second])
            ->and($exception->getMessage())->toContain((string) $second);
    }

    expect(app(CompactionPlanner::class)->plan($root, $first)->stretch)->toBe([$first])
        ->and($third)->toBeGreaterThan($second);
});

it('refuses a stretch holding a row of another schema epoch than the anchor', function (): void {
    [$root, [, $first]] = compaction_planner_record(['First']);
    Schema::table(VersionedRelationRoot::TABLE, function (Blueprint $table): void {
        $table->string('subtitle')->nullable();
    });
    app(VersionEpochs::class)->flush();
    $root = CoveredRelationRoot::query()->findOrFail($root->getKey());
    $root->update(['title' => 'Second']);
    $second = (int) $root->currentRevision();
    // The baseline the new epoch carried is taken away, so the anchor stays in the old epoch.
    VersionSet::query()->whereKey($second)->toBase()->update(['kind' => VersionSetKind::Change->value, 'baseline_from_sequence' => null]);

    expect(fn () => app(CompactionPlanner::class)->plan($root, $second))
        ->toThrow(CompactionRefusedException::class, 'The schema of the record changed between the anchor and the cut-off.')
        ->and(app(CompactionPlanner::class)->plan($root, $first)->stretch)->toBe([$first]);
});

it('refuses a cut-off with no complete anchor at or before it', function (): void {
    [$root, [$created, $first]] = compaction_planner_record(['First']);
    compaction_planner_mark($created, VersionCaptureQuality::BestEffort);

    expect(fn () => app(CompactionPlanner::class)->plan($root, $first))
        ->toThrow(CompactionRefusedException::class, 'The record has no complete anchor at or before the cut-off.');
});

it('refuses a cut-off that is a revision of another record', function (): void {
    [$root] = compaction_planner_record(['First']);
    [, [$other]] = compaction_planner_record([]);

    expect(fn () => app(CompactionPlanner::class)->plan($root, $other))
        ->toThrow(CompactionRefusedException::class, 'The cut-off is not a revision of this record.');
});

it('refuses a record deleted for good', function (): void {
    [$root] = compaction_planner_record(['First']);
    $root->delete();
    // The snapshot set is the record's only history left (D35).
    $snapshot = (int) $root->currentRevision();

    expect(fn () => app(CompactionPlanner::class)->plan($root, $snapshot))
        ->toThrow(CompactionRefusedException::class, 'The record was deleted for good: its snapshot is not compacted.');
});
