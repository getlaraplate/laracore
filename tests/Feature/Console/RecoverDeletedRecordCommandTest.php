<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationRoot;
use Laraplate\Core\Tests\Stubs\Versioning\Relations\VersionedRelationSubject;

/*
 * `versions:recover` recreates a record deleted for good from its snapshot (D29), for the console (D63).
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
    Schema::dropIfExists(VersionedRelationRoot::PIVOT_TABLE);
    Schema::dropIfExists(VersionedRelationSubject::TABLE);
    Schema::dropIfExists(VersionedRelationRoot::TABLE);
});

it('recovers a record and names the links it could not restore', function (): void {
    $root = VersionedRelationRoot::query()->create(['title' => 'First']);
    $gone = VersionedRelationSubject::query()->create(['name' => 'Gone']);
    $root->categories()->attach($gone->getKey());
    $id = (int) $root->getKey();
    $root->delete();
    $gone->delete();

    $this->artisan('versions:recover', ['model' => VersionedRelationRoot::class, 'id' => (string) $id])
        ->expectsOutputToContain('Recovered')
        ->expectsOutputToContain("Not linked again through 'categories'")
        ->assertSuccessful();

    expect(VersionedRelationRoot::query()->whereKey($id)->exists())->toBeTrue();
});

it('accepts a morph alias', function (): void {
    $previous = Relation::morphMap();
    Relation::morphMap(['recovery_test_root' => VersionedRelationRoot::class]);

    try {
        $root = VersionedRelationRoot::query()->create(['title' => 'First']);
        $id = (int) $root->getKey();
        $root->delete();

        $this->artisan('versions:recover', ['model' => 'recovery_test_root', 'id' => (string) $id])->assertSuccessful();

        expect(VersionedRelationRoot::query()->whereKey($id)->exists())->toBeTrue();
    } finally {
        Relation::morphMap($previous, false);
    }
});

it('prints the reason of a refusal and fails', function (): void {
    $this->artisan('versions:recover', ['model' => VersionedRelationRoot::class, 'id' => '987654'])
        ->expectsOutputToContain('[no-snapshot]')
        ->assertFailed();

    $this->artisan('versions:recover', ['model' => 'NotAModel', 'id' => '1'])->assertFailed();
});
