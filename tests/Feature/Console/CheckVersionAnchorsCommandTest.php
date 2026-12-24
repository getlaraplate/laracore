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
use Laraplate\Core\Versioning\VersionEpochs;

/*
 * `versions:check-anchors` lists the live records whose history does not start from a complete image (D18), and fails
 * when it lists any. A record deleted for good is left out: its snapshot is its history.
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
 * A record created and renamed once, with the revision of its creation.
 *
 * @return array{CoveredRelationRoot, int}
 */
function check_anchors_record(): array
{
    $root = CoveredRelationRoot::query()->create(['title' => 'Created']);
    $created = (int) $root->currentRevision();
    $root->update(['title' => 'First']);

    return [$root, $created];
}

it('lists no record whose history starts from its creation', function (): void {
    check_anchors_record();

    $this->artisan('versions:check-anchors', ['--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain('Every history starts from a complete image.')
        ->assertExitCode(0);
});

it('lists a record whose earliest revision is not a baseline, and fails', function (): void {
    [$root, $created] = check_anchors_record();
    [$healthy] = check_anchors_record();
    VersionSet::query()->whereKey($created)->toBase()->update(['kind' => VersionSetKind::Change->value]);

    $this->artisan('versions:check-anchors', ['--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain(sprintf('%s #%s: the earliest revision, %d, is not a baseline', CoveredRelationRoot::class, (string) $root->getKey(), $created))
        ->doesntExpectOutputToContain(sprintf('%s #%s:', CoveredRelationRoot::class, (string) $healthy->getKey()))
        ->expectsOutputToContain('1 record(s) whose history does not start from a complete image.')
        ->assertExitCode(1);
});

it('lists a record whose earliest baseline was not captured atomically', function (): void {
    [$root, $created] = check_anchors_record();
    VersionSet::query()->whereKey($created)->toBase()->update(['capture' => VersionCaptureQuality::BestEffort->value]);

    $this->artisan('versions:check-anchors', ['--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain(sprintf('%s #%s: the earliest revision, %d, was not captured atomically', CoveredRelationRoot::class, (string) $root->getKey(), $created))
        ->assertExitCode(1);
});

it('lists a record whose earliest baseline holds no image of its columns', function (): void {
    [$root, $created] = check_anchors_record();
    Version::query()->where('version_set_id', $created)->whereNull('relation_path')->delete();

    $this->artisan('versions:check-anchors', ['--model' => CoveredRelationRoot::class])
        ->expectsOutputToContain(sprintf('%s #%s: the earliest revision, %d, holds no image of the record', CoveredRelationRoot::class, (string) $root->getKey(), $created))
        ->assertExitCode(1);
});

it('leaves out a record deleted for good', function (): void {
    [$root] = check_anchors_record();
    $root->delete();

    $this->artisan('versions:check-anchors', ['--model' => CoveredRelationRoot::class])->assertExitCode(0);
});

it('refuses a model that keeps no history', function (): void {
    $this->artisan('versions:check-anchors', ['--model' => 'App\\Models\\ThisModelDoesNotExist'])->assertExitCode(1);
});
