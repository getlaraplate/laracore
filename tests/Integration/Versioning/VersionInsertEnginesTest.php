<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Tests\Stubs\Versioning\VersionedDocument;

/*
 * A version row has a `sequence` column. yajra/laravel-oci8 reads `$model->sequence` of a model the Eloquent builder
 * inserts as the name of the sequence its key comes from, so on Oracle every version insert asked for the next
 * value of a sequence named "1" (ORA-02289). The engines group runs this on every engine.
 */

uses()->group('engines');

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);

    Schema::dropIfExists(VersionedDocument::TABLE);
    Schema::create(VersionedDocument::TABLE, static function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->timestamps();
        $table->softDeletes();
    });
});

afterEach(function (): void {
    Schema::dropIfExists(VersionedDocument::TABLE);
});

it('stores the versions of a record with their keys and sequence numbers on the database it runs on', function (): void {
    $document = VersionedDocument::query()->create(['title' => 'First']);
    $document->update(['title' => 'Second']);

    $versions = $document->versions()->orderOldestFirst()->get();

    // Each save opens a version set of its own, whose rows are numbered from 1.
    expect($versions)->toHaveCount(2)
        ->and($versions->map(static fn (Version $version): int => (int) $version->sequence)->all())->toBe([1, 1])
        ->and($versions->every(static fn (Version $version): bool => (int) $version->getKey() > 0))->toBeTrue()
        ->and($versions->modelKeys())->toHaveCount(2)->each->not->toBeNull()
        ->and(Version::query()->whereKey($versions->modelKeys())->count())->toBe(2);
});
