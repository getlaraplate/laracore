<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionEpoch;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocument;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocumentTranslation;
use Laraplate\Core\Versioning\Exceptions\RevertRefusedException;
use Laraplate\Core\Versioning\RevisionReverter;
use Laraplate\Core\Versioning\VersionEpochs;

/*
 * The check a complete revert runs before it writes must only read: a shape the table has never written under yet
 * gets no epoch row from the check, and the revision still counts as changed.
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

it('reports a changed epoch without inserting one when the table changed since the revision', function (): void {
    $document = TranslatedDocument::query()->create(['code' => 'doc']);
    $revision = (int) $document->currentRevision();
    $epochs_before = VersionEpoch::query()->count();

    Schema::table(TranslatedDocument::TABLE, function (Blueprint $table): void {
        $table->string('note')->nullable();
    });
    // A new process reads the schema afresh; the cache of the epochs written earlier in this one would hide the change.
    app(VersionEpochs::class)->flush();

    $blockers = app(RevisionReverter::class)->completeRevertBlockers($document->fresh(), $revision);

    expect($blockers)->toContain(RevertRefusedException::EPOCH_CHANGED)
        ->and(VersionEpoch::query()->count())->toBe($epochs_before);
});
