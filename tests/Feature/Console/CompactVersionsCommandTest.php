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
use Laraplate\Core\Versioning\AggregateAnchors;
use Laraplate\Core\Versioning\VersionEpochs;

/*
 * `versions:compact` picks a cut-off per record, by age or by count, and compacts each record there (D18, D64): a
 * refused record is reported with its reason and the others go on, a record deleted for good is never touched, and a
 * dry run writes nothing.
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
 * A record created, then renamed once per title: its revisions in order, its creation first.
 *
 * @param  list<string>  $titles
 * @return array{CoveredRelationRoot, list<int>}
 */
function compact_command_record(array $titles): array
{
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $sets = [(int) $root->currentRevision()];

    foreach ($titles as $title) {
        $root->update(['title' => $title]);
        $sets[] = (int) $root->currentRevision();
    }

    return [$root, $sets];
}

/**
 * @return array{int, int, int}
 */
function compact_command_counts(): array
{
    return [Version::query()->count(), VersionSet::query()->count(), Version::query()->whereNotNull('compacted_at')->count()];
}

it('refuses to run without exactly one of --older-than and --keep, and writes nothing', function (array $options): void {
    compact_command_record(['First', 'Second']);
    $counts = compact_command_counts();

    $this->artisan('versions:compact', $options)
        ->expectsOutputToContain('Give exactly one of --older-than=<days> and --keep=<count>.')
        ->assertExitCode(1);

    expect(compact_command_counts())->toBe($counts);
})->with([
    'neither' => [[]],
    'both' => [['--older-than' => '30', '--keep' => '2']],
    'an age with no value beside a count' => [['--older-than' => null, '--keep' => '2']],
]);

it('refuses a limit that is not a whole number and an id without a model', function (): void {
    $this->artisan('versions:compact', ['--keep' => 'two'])->assertExitCode(1);
    $this->artisan('versions:compact', ['--keep' => '2', '--id' => '1'])
        ->expectsOutputToContain('--id needs --model.')
        ->assertExitCode(1);
    $this->artisan('versions:compact', ['--keep' => '2', '--model' => 'App\\Models\\ThisModelDoesNotExist'])->assertExitCode(1);
});

it('compacts with --keep at the revision that leaves that many newer ones after it', function (): void {
    [$root, [, $first, $second, $third, $fourth]] = compact_command_record(['First', 'Second', 'Third', 'Fourth']);

    $this->artisan('versions:compact', ['--keep' => '2', '--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain('Compacted: 1, refused: 0, left as they were: 0.')
        ->assertExitCode(0);

    expect(app(AggregateAnchors::class)->compactedBefore($root))->toBe($second)
        ->and(VersionSet::query()->whereKey($first)->exists())->toBeFalse()
        ->and(VersionSet::query()->whereKey([$third, $fourth])->count())->toBe(2);
});

it('compacts with --older-than at the latest revision older than that many days', function (): void {
    $this->travelTo(now()->subDays(40));
    [$root, [, $old]] = compact_command_record(['Old']);
    $this->travelBack();
    $root->update(['title' => 'Recent']);
    $recent = (int) $root->currentRevision();

    $this->artisan('versions:compact', ['--older-than' => '30', '--model' => CoveredRelationRoot::class])->assertExitCode(0);

    expect(app(AggregateAnchors::class)->compactedBefore($root))->toBe($old)
        ->and(Version::query()->where('version_set_id', $recent)->whereNotNull('compacted_at')->exists())->toBeFalse();
});

it('leaves a record with nothing old enough as it was', function (): void {
    compact_command_record(['First']);
    $counts = compact_command_counts();

    $this->artisan('versions:compact', ['--older-than' => '30', '--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain('Compacted: 0, refused: 0, left as they were: 1.')
        ->assertExitCode(0);

    expect(compact_command_counts())->toBe($counts);
});

it('narrows to one record with --model and --id', function (): void {
    [$first_record] = compact_command_record(['First', 'Second']);
    [$second_record] = compact_command_record(['First', 'Second']);

    $this->artisan('versions:compact', ['--keep' => '0', '--model' => CoveredRelationRoot::class, '--id' => (string) $first_record->getKey()])->assertExitCode(0);

    expect(app(AggregateAnchors::class)->compactedBefore($first_record))->not->toBeNull()
        ->and(app(AggregateAnchors::class)->compactedBefore($second_record))->toBeNull();
});

it('reports what it would compact with --dry-run and writes nothing', function (): void {
    [$root, [, , $second]] = compact_command_record(['First', 'Second']);
    $counts = compact_command_counts();

    $this->artisan('versions:compact', ['--keep' => '0', '--model' => CoveredRelationRoot::class, '--dry-run' => true])
        ->expectsOutputToContain(sprintf('%s #%s at revision %d: 0 set(s) before the anchor, 2 in the stretch.', CoveredRelationRoot::class, (string) $root->getKey(), $second))
        ->expectsOutputToContain('Would compact: 1, refused: 0, left as they were: 0.')
        ->assertExitCode(0);

    expect(compact_command_counts())->toBe($counts);
});

it('reports a refused record with its reason and compacts the others', function (): void {
    [$refused, [, $gap]] = compact_command_record(['First', 'Second']);
    [$compacted] = compact_command_record(['First', 'Second']);
    VersionSet::query()->whereKey($gap)->toBase()->update(['capture' => VersionCaptureQuality::BestEffort->value]);

    $this->artisan('versions:compact', ['--keep' => '0', '--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain('[not-atomic]')
        ->expectsOutputToContain('Compacted: 1, refused: 1, left as they were: 0.')
        ->assertExitCode(0);

    expect(app(AggregateAnchors::class)->compactedBefore($refused))->toBeNull()
        ->and(app(AggregateAnchors::class)->compactedBefore($compacted))->not->toBeNull();
});

it('rewrites the cut-off as a snapshot with --snapshot', function (): void {
    [$root, [$created, , $second]] = compact_command_record(['First', 'Second']);

    $this->artisan('versions:compact', ['--keep' => '0', '--model' => CoveredRelationRoot::class, '--snapshot' => true])->assertExitCode(0);

    expect(VersionSet::query()->findOrFail($second)->kind)->toBe(VersionSetKind::Baseline)
        ->and(VersionSet::query()->whereKey($created)->exists())->toBeFalse()
        ->and($root->fresh()->title)->toBe('Second');
});

it('never touches a record deleted for good', function (): void {
    [$root] = compact_command_record(['First', 'Second']);
    $root->delete();
    $counts = compact_command_counts();

    $this->artisan('versions:compact', ['--keep' => '0', '--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain('Compacted: 0, refused: 0, left as they were: 0.')
        ->assertExitCode(0);

    expect(compact_command_counts())->toBe($counts);
});
