<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\VersionSetKind;
use Laraplate\Core\Models\Permission;
use Laraplate\Core\Models\RecordOrigin;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Support\PermissionName;
use Laraplate\Core\Tests\Stubs\Versioning\RecoveryDocument;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationRoot;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationSubject;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocument;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocumentTranslation;
use Laraplate\Core\Tests\Stubs\Versioning\VersionedDocument;
use Laraplate\Core\Versioning\Exceptions\RecoveryRefusedException;
use Laraplate\Core\Versioning\HardDeleteCoordinator;
use Laraplate\Core\Versioning\HardDeleteRecovery;
use Laraplate\Core\Versioning\HardDeleteSnapshots;

/*
 * A record deleted for good is recreated from its snapshot (D29, D55): the same key, its columns, its locales, its
 * links whose record still exists and its origins, as one `baseline` set of reason `recovered` (D60); the snapshot is
 * consumed. A refusal writes nothing and leaves the snapshot.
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
    Schema::dropIfExists(RecoveryDocument::TABLE);
    Schema::dropIfExists(VersionedRelationRoot::PIVOT_TABLE);
    Schema::dropIfExists(VersionedRelationSubject::TABLE);
    Schema::dropIfExists(VersionedRelationRoot::TABLE);
    Schema::dropIfExists(TranslatedDocumentTranslation::TABLE);
    Schema::dropIfExists(TranslatedDocument::TABLE);
});

function recovery_documents_table(bool $internal_code_required): void
{
    Schema::create(RecoveryDocument::TABLE, function (Blueprint $table) use ($internal_code_required): void {
        $table->id();
        $table->string('title');
        $table->text('secret')->nullable();
        $table->text('meta')->nullable();
        $table->text('token')->nullable();
        $internal_code_required ? $table->string('internal_code') : $table->string('internal_code')->nullable();
        $table->timestamps();
    });
}

function recovery_snapshot_of(string $class, int $id): ?VersionSet
{
    $model = new $class;

    return app(HardDeleteSnapshots::class)->forRoot($model->getMorphClass(), (string) $id, $model->getTable());
}

it('recreates a record with its key, columns, locales and origin, as a baseline of reason recovered', function (): void {
    $document = TranslatedDocument::query()->create(['code' => 'doc']);
    $document->setTranslation('en', ['title' => 'Title', 'body' => 'Body']);
    $document->setTranslation('it', ['title' => 'Titolo', 'body' => 'Testo']);
    RecordOrigin::query()->create([
        'referable_type' => $document->getMorphClass(),
        'referable_id' => $document->getKey(),
        'source_key' => 'feed',
        'external_id' => 'ext-1',
    ]);
    $id = (int) $document->getKey();
    $document->delete();

    $report = app(HardDeleteRecovery::class)->recover(TranslatedDocument::class, $id);
    $set = VersionSet::query()->findOrFail($report->revision);

    expect($report->record->getKey())->toBe($id)
        ->and(TranslatedDocument::query()->withoutGlobalScopes()->findOrFail($id)->code)->toBe('doc')
        ->and(TranslatedDocumentTranslation::query()->where('translated_document_id', $id)->orderBy('locale')->get()->map(fn (TranslatedDocumentTranslation $translation): array => [$translation->locale, $translation->title])->all())
        ->toBe([['en', 'Title'], ['it', 'Titolo']])
        ->and(RecordOrigin::query()->where('referable_id', $id)->where('referable_type', $document->getMorphClass())->value('external_id'))->toBe('ext-1')
        ->and($set->kind)->toBe(VersionSetKind::Baseline)
        ->and($set->reason)->toBe(HardDeleteCoordinator::RECOVERED_REASON)
        ->and(recovery_snapshot_of(TranslatedDocument::class, $id))->toBeNull()
        ->and($report->isPartial())->toBeFalse();
});

it('restores the links whose record still exists and names the others', function (): void {
    $root = VersionedRelationRoot::query()->create(['title' => 'First']);
    $kept = VersionedRelationSubject::query()->create(['name' => 'Kept']);
    $gone = VersionedRelationSubject::query()->create(['name' => 'Gone']);
    $root->categories()->attach($kept->getKey(), ['position' => 1]);
    $root->categories()->attach($gone->getKey(), ['position' => 2]);
    $id = (int) $root->getKey();
    $root->delete();
    $gone->delete();

    $report = app(HardDeleteRecovery::class)->recover(VersionedRelationRoot::class, $id);

    expect(VersionedRelationRoot::query()->findOrFail($id)->categories()->pluck('name')->all())->toBe(['Kept'])
        ->and($report->skippedSubjects)->toBe(['categories' => [$gone->getKey()]])
        ->and($report->isPartial())->toBeTrue();
});

it('refuses a record whose key is taken, writing nothing and keeping the snapshot', function (): void {
    $document = TranslatedDocument::query()->create(['code' => 'doc']);
    $id = (int) $document->getKey();
    $document->delete();
    TranslatedDocument::query()->toBase()->insert(['id' => $id, 'code' => 'squatter', 'lock_version' => 1]);

    expect(fn () => app(HardDeleteRecovery::class)->recover(TranslatedDocument::class, $id))
        ->toThrow(RecoveryRefusedException::class, 'Another record now uses the key')
        ->and(TranslatedDocument::query()->withoutGlobalScopes()->findOrFail($id)->code)->toBe('squatter')
        ->and(recovery_snapshot_of(TranslatedDocument::class, $id))->not->toBeNull();
});

it('refuses a record whose table requires a value its history never kept', function (): void {
    recovery_documents_table(internal_code_required: true);
    $document = RecoveryDocument::query()->create(['title' => 'Kept', 'internal_code' => 'X-1']);
    $id = (int) $document->getKey();
    $document->delete();

    try {
        app(HardDeleteRecovery::class)->recover(RecoveryDocument::class, $id);
        $this->fail('The recovery should have been refused.');
    } catch (RecoveryRefusedException $exception) {
        expect($exception->reason)->toBe(RecoveryRefusedException::MISSING_REQUIRED_VALUE)
            ->and($exception->columns)->toBe(['internal_code']);
    }

    expect(RecoveryDocument::query()->whereKey($id)->exists())->toBeFalse()
        ->and(recovery_snapshot_of(RecoveryDocument::class, $id))->not->toBeNull();
});

it('reads an encrypted attribute back in clear', function (): void {
    recovery_documents_table(internal_code_required: false);
    $document = RecoveryDocument::query()->create(['title' => 'Kept', 'secret' => 'shh']);
    $id = (int) $document->getKey();
    $document->delete();

    app(HardDeleteRecovery::class)->recover(RecoveryDocument::class, $id);

    expect(RecoveryDocument::query()->findOrFail($id)->secret)->toBe('shh');
});

it('refuses a record with no snapshot', function (): void {
    expect(fn () => app(HardDeleteRecovery::class)->recover(TranslatedDocument::class, 987654))
        ->toThrow(RecoveryRefusedException::class, 'no snapshot left');
});

it('lets a superadmin recover a model whose write guard would ask insert', function (): void {
    $document = TranslatedDocument::query()->create(['code' => 'doc']);
    $id = (int) $document->getKey();
    $document->delete();
    Permission::findOrCreate(PermissionName::forClass(TranslatedDocument::class, 'insert'), 'web');
    $superadmin = User::factory()->create();
    $superadmin->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));
    $this->actingAs($superadmin);

    app(HardDeleteRecovery::class)->recover(TranslatedDocument::class, $id);

    expect(TranslatedDocument::query()->withoutGlobalScopes()->whereKey($id)->exists())->toBeTrue();
});

it('writes cast columns back as stored, never through their casts again', function (): void {
    recovery_documents_table(internal_code_required: false);
    $document = RecoveryDocument::query()->create(['title' => 'Kept', 'meta' => ['a' => 1], 'token' => 'tok']);
    $id = (int) $document->getKey();
    $document->delete();

    app(HardDeleteRecovery::class)->recover(RecoveryDocument::class, $id);
    $recovered = RecoveryDocument::query()->findOrFail($id);

    expect($recovered->meta)->toBe(['a' => 1])
        ->and($recovered->token)->toBe('tok');
});

it('brings back alive a record that was purged from the bin', function (): void {
    Schema::create(VersionedDocument::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('subtitle')->nullable();
        $table->string('status')->default('draft');
        $table->timestamps();
        $table->softDeletes();
    });

    try {
        $document = VersionedDocument::query()->create(['title' => 'Binned']);
        $id = (int) $document->getKey();
        $document->delete();
        VersionedDocument::withTrashed()->findOrFail($id)->forceDelete();

        app(HardDeleteRecovery::class)->recover(VersionedDocument::class, $id);

        expect(VersionedDocument::query()->find($id)?->title)->toBe('Binned');
    } finally {
        Schema::dropIfExists(VersionedDocument::TABLE);
    }
});

it('skips and names a column the table dropped since the delete', function (): void {
    Schema::create(VersionedDocument::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('subtitle')->nullable();
        $table->string('status')->default('draft');
        $table->timestamps();
        $table->softDeletes();
    });

    try {
        $document = VersionedDocument::query()->create(['title' => 'Kept', 'subtitle' => 'Dropped']);
        $id = (int) $document->getKey();
        $document->forceDelete();
        Schema::table(VersionedDocument::TABLE, function (Blueprint $table): void {
            $table->dropColumn('subtitle');
        });

        $report = app(HardDeleteRecovery::class)->recover(VersionedDocument::class, $id);

        expect($report->skippedColumns)->toBe(['subtitle'])
            ->and($report->isPartial())->toBeTrue()
            ->and(VersionedDocument::query()->findOrFail($id)->title)->toBe('Kept');
    } finally {
        Schema::dropIfExists(VersionedDocument::TABLE);
    }
});

it('skips and names an import origin another record holds now', function (): void {
    $document = TranslatedDocument::query()->create(['code' => 'doc']);
    $origin = ['source_key' => 'feed', 'external_id' => 'ext-1'];
    RecordOrigin::query()->create([...$origin, 'referable_type' => $document->getMorphClass(), 'referable_id' => $document->getKey()]);
    $id = (int) $document->getKey();
    $document->delete();
    $reimported = TranslatedDocument::query()->create(['code' => 'reimported']);
    RecordOrigin::query()->create([...$origin, 'referable_type' => $reimported->getMorphClass(), 'referable_id' => $reimported->getKey()]);

    $report = app(HardDeleteRecovery::class)->recover(TranslatedDocument::class, $id);

    expect($report->skippedOrigins)->toBe([$origin])
        ->and(TranslatedDocument::query()->withoutGlobalScopes()->findOrFail($id)->code)->toBe('doc')
        ->and(RecordOrigin::query()->where('referable_id', $reimported->getKey())->exists())->toBeTrue();
});

