<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocument;
use Laraplate\Core\Tests\Stubs\Versioning\TranslatedDocumentTranslation;

/*
 * The snapshots of the records deleted for good expire after `hard_deletes.expiration_days` (D35):
 * `versions:purge-deleted` removes them with their rows, keeps the newer ones and every edit set, and does nothing at 0.
 */

beforeEach(function (): void {
    config()->set('versionable.version_model', Version::class);
    config()->set('core.hard_deletes.expiration_days', 30);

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
    $this->travelBack();
    Schema::dropIfExists(TranslatedDocumentTranslation::TABLE);
    Schema::dropIfExists(TranslatedDocument::TABLE);
});

/**
 * A document with an Italian locale, deleted for good the given number of days ago: the id of its snapshot set.
 */
function purge_deleted_snapshot(object $test, int $days_ago): int
{
    $test->travelTo(now()->subDays($days_ago));
    $document = TranslatedDocument::query()->create(['code' => 'gone-' . $days_ago]);
    $document->setTranslation('it', ['title' => 'Titolo', 'body' => 'Testo']);
    $document->delete();
    $test->travelBack();

    return (int) Version::query()
        ->without('versionable')
        ->where('change_type', VersionChangeType::Deleted->value)
        ->whereNull('relation_path')
        ->where('versionable_id', $document->getKey())
        ->value('version_set_id');
}

it('removes the snapshots older than the limit with their rows, and keeps the newer ones and every edit set', function (): void {
    $expired = purge_deleted_snapshot($this, 40);
    $recent = purge_deleted_snapshot($this, 10);
    $this->travelTo(now()->subDays(40));
    $living = TranslatedDocument::query()->create(['code' => 'living']);
    $this->travelBack();
    $edit_sets = VersionSet::query()->where('root_id', (string) $living->getKey())->where('root_table_ref', TranslatedDocument::TABLE)->count();

    $this->artisan('versions:purge-deleted')->assertSuccessful();

    expect(VersionSet::query()->whereKey($expired)->exists())->toBeFalse()
        ->and(Version::query()->where('version_set_id', $expired)->count())->toBe(0)
        ->and(VersionSet::query()->whereKey($recent)->exists())->toBeTrue()
        ->and(Version::query()->where('version_set_id', $recent)->where('relation_path', 'translations')->count())->toBe(1)
        ->and(VersionSet::query()->where('root_id', (string) $living->getKey())->where('root_table_ref', TranslatedDocument::TABLE)->count())->toBe($edit_sets)
        ->and($edit_sets)->toBeGreaterThan(0);
});

it('removes nothing while the setting is 0', function (): void {
    $expired = purge_deleted_snapshot($this, 400);
    config()->set('core.hard_deletes.expiration_days', 0);

    $this->artisan('versions:purge-deleted')->assertSuccessful();

    expect(VersionSet::query()->whereKey($expired)->exists())->toBeTrue();
});

it('purges whatever the versioning setting of the table says now', function (): void {
    $expired = purge_deleted_snapshot($this, 40);
    Setting::factory()->persistedWithoutApprovalCapture()->create([
        'name' => 'versioning.strategy.' . TranslatedDocument::TABLE,
        'type' => 'json',
        'value' => false,
        'choices' => [false, ...VersionStrategy::cases()],
        'group_name' => 'versioning',
    ]);

    $this->artisan('versions:purge-deleted')->assertSuccessful();

    expect(VersionSet::query()->whereKey($expired)->exists())->toBeFalse();
});

it('exposes when a snapshot expires on its root row only', function (): void {
    $snapshot = purge_deleted_snapshot($this, 10);
    $root_row = Version::query()->where('version_set_id', $snapshot)->whereNull('relation_path')->sole();
    $locale_row = Version::query()->where('version_set_id', $snapshot)->where('relation_path', 'translations')->sole();
    $living = TranslatedDocument::query()->create(['code' => 'living']);
    $edit_row = $living->versions()->firstOrFail();

    expect($root_row->expires_at?->toDateTimeString())->toBe($root_row->created_at->addDays(30)->toDateTimeString())
        ->and($root_row->expires_in)->toBeGreaterThan(20 * 86400 - 60)->toBeLessThanOrEqual(20 * 86400)
        ->and($locale_row->expires_at)->toBeNull()
        ->and($locale_row->expires_in)->toBeNull()
        ->and($edit_row->expires_at)->toBeNull()
        ->and($root_row->toArray())->not->toHaveKey('expires_at')
        ->and($root_row->append(['expires_at', 'expires_in'])->toArray())->toHaveKeys(['expires_at', 'expires_in']);

    config()->set('core.hard_deletes.expiration_days', 5);

    expect($root_row->expires_in)->toBe(0);

    config()->set('core.hard_deletes.expiration_days', 0);

    expect($root_row->expires_at)->toBeNull()
        ->and($root_row->expires_in)->toBeNull();
});
