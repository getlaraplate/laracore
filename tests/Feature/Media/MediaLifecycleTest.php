<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Events\ModelRequiresIndexing;
use Laraplate\Core\Models\Media;
use Laraplate\Core\Models\ModelEmbedding;
use Laraplate\Core\Services\PerModelSettingResolver;
use Laraplate\Core\Tests\Stubs\Search\MediaOwnerStubModel;
use Laraplate\Core\Tests\Support\FakeVectorProfile;

beforeEach(function (): void {
    FakeVectorProfile::none();
    Schema::create('media_owner_stubs', function ($table): void {
        $table->id();
        $table->string('title')->nullable();
    });
});

/**
 * @return array{0: MediaOwnerStubModel, 1: Media}
 */
function lifecycleOwnerWithMedia(): array
{
    $owner = MediaOwnerStubModel::query()->create(['title' => 'Article']);

    $media = new Media();
    $media->forceFill([
        'collection_name' => 'default',
        'name' => 'photo',
        'file_name' => 'photo.jpg',
        'mime_type' => 'image/jpeg',
        'disk' => 'public',
        'size' => 123,
        'model_type' => $owner->getMorphClass(),
        'model_id' => $owner->getKey(),
        'custom_properties' => ['content_hash' => 'h1', 'description' => 'before'],
        'manipulations' => [],
        'generated_conversions' => [],
        'responsive_images' => [],
    ]);
    $media->saveQuietly();

    return [$owner, $media];
}

function assertOwnerReindexed(MediaOwnerStubModel $owner): void
{
    Event::assertDispatched(
        ModelRequiresIndexing::class,
        static fn (ModelRequiresIndexing $event): bool => $event->model instanceof MediaOwnerStubModel && $event->model->is($owner),
    );
}

it('reindexes the owner when a media display field is edited', function (): void {
    [$owner, $media] = lifecycleOwnerWithMedia();
    Event::fake([ModelRequiresIndexing::class]);

    $media->setCustomProperty('description', 'after')->save();

    assertOwnerReindexed($owner);
});

it('reindexes the owner when a media is soft-deleted and when it is restored', function (): void {
    [$owner, $media] = lifecycleOwnerWithMedia();

    Event::fake([ModelRequiresIndexing::class]);
    $media->delete();
    assertOwnerReindexed($owner);

    Event::fake([ModelRequiresIndexing::class]);
    Media::query()->withoutGlobalScopes()->whereKey($media->getKey())->firstOrFail()->restore();
    assertOwnerReindexed($owner);
});

it('drops the media embeddings and reindexes the owner on force delete', function (): void {
    [$owner, $media] = lifecycleOwnerWithMedia();
    $media->embeddings()->create(['embedding' => [0.1, 0.2], 'locale' => null, 'model_key' => 'k', 'content_hash' => 'x']);
    Event::fake([ModelRequiresIndexing::class]);

    $media->forceDelete();

    expect(ModelEmbedding::query()->where('model_type', $media->getMorphClass())->where('model_id', $media->getKey())->exists())->toBeFalse();
    assertOwnerReindexed($owner);
});

it('tolerates a media whose owner class no longer exists', function (): void {
    [, $media] = lifecycleOwnerWithMedia();
    Media::query()->whereKey($media->getKey())->update(['model_type' => 'Modules\\Disabled\\Models\\Gone']);

    Media::query()->findOrFail($media->getKey())->forceDelete();

    expect(Media::query()->withoutGlobalScopes()->whereKey($media->getKey())->exists())->toBeFalse();
});

it('removes the files and the embeddings when a media is deleted with soft deletes switched off', function (): void {
    Storage::fake('public');
    [$owner, $media] = lifecycleOwnerWithMedia();
    Storage::disk('public')->put($media->getPathRelativeToRoot(), 'bytes');
    $media->embeddings()->create(['embedding' => [0.1, 0.2], 'locale' => null, 'model_key' => 'k', 'content_hash' => 'x']);
    DB::table(CoreTables::Settings->value)->updateOrInsert(
        ['name' => PerModelSettingResolver::nameFor(CoreDatabaseSeeder::SOFT_DELETES_NAME_PREFIX, $media->getTable())],
        [
            'value' => json_encode(false),
            'encrypted' => false,
            'type' => SettingTypeEnum::Boolean->value,
            'group_name' => 'soft_deletes',
            'description' => 'Soft deletes of media switched off',
            'created_at' => now(),
            'updated_at' => now(),
        ],
    );
    app(PerModelSettingResolver::class)->flushGroup('soft_deletes');
    app(PerModelSettingResolver::class)->flushNameIndex();
    app()->forgetInstance(PerModelSettingResolver::class);
    Event::fake([ModelRequiresIndexing::class]);

    Media::query()->findOrFail($media->getKey())->delete();

    expect(Media::query()->withoutGlobalScopes()->whereKey($media->getKey())->exists())->toBeFalse()
        ->and(Storage::disk('public')->exists($media->getPathRelativeToRoot()))->toBeFalse()
        ->and(ModelEmbedding::query()->where('model_type', $media->getMorphClass())->where('model_id', $media->getKey())->exists())->toBeFalse();
    assertOwnerReindexed($owner);
});

it('mirrors the extracted content hash into the content_hash column through the metadata writer', function (): void {
    Storage::fake('public');
    [, $media] = lifecycleOwnerWithMedia();
    $media->forceFill(['custom_properties' => [], 'content_hash' => null])->saveQuietly();

    $path = $media->getPath();
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, 'real file bytes');

    resolve(Laraplate\Core\Media\MediaMetadataService::class)->writeFor($media);

    $fresh = $media->fresh();

    expect($fresh->content_hash)->not->toBeNull()
        ->and($fresh->content_hash)->toBe($fresh->custom_properties['content_hash']);
});

it('writes the content hash column when a file is added through the media library', function (): void {
    Storage::fake('public');
    $owner = MediaOwnerStubModel::query()->create(['title' => 'Article']);

    $media = $owner->addMediaFromString('uploaded bytes')
        ->usingFileName('doc.txt')
        ->toMediaCollection('default', 'public');

    $fresh = $media->fresh();

    expect($fresh->content_hash)->toBe(hash('sha256', 'uploaded bytes'))
        ->and($fresh->custom_properties['content_hash'])->toBe($fresh->content_hash);
});
