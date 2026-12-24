<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Tests\Fixtures\FakeTranslatableModel;

beforeEach(function (): void {
    HasTranslations::resetLocaleCache();

    Schema::create('fake_translatable_models', function (Blueprint $table): void {
        $table->id();
        $table->string('title')->nullable();
        $table->string('slug')->nullable();
        $table->json('components')->nullable();
        $table->timestamps();
    });

    Schema::create('fake_translatable_model_translations', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('fake_translatable_model_id')->constrained('fake_translatable_models')->cascadeOnDelete();
        $table->string('locale');
        $table->string('title')->nullable();
        $table->string('slug')->nullable();
        $table->json('components')->nullable();
        $table->timestamps();
    });
});

afterEach(function (): void {
    HasTranslations::resetLocaleCache();
});

it('stages the translations of a request and of a stored change in the same shape', function (): void {
    $model = new FakeTranslatableModel();

    $model->fillTranslations([['locale' => 'en', 'title' => 'Hello', 'unknown_field' => 'dropped']]);
    $model->fillTranslations(['en' => ['slug' => 'hello']]);

    expect($model->pendingTranslations())->toBe(['en' => ['title' => 'Hello', 'slug' => 'hello']]);
});

it('refuses a locale the application does not have', function (): void {
    expect(fn () => (new FakeTranslatableModel())->fillTranslations([['locale' => 'xx', 'title' => 'Nowhere']]))
        ->toThrow(InvalidArgumentException::class);
});

it('drops what is staged', function (): void {
    $model = new FakeTranslatableModel();
    $model->fillTranslations([['locale' => 'en', 'title' => 'Hello']]);

    $model->clearPendingTranslations();

    expect($model->pendingTranslations())->toBe([]);
});

it('reads the stored text of the locales and fields a change names', function (): void {
    $model = FakeTranslatableModel::query()->create([]);
    $model->setTranslation('en', ['title' => 'Stored', 'slug' => 'stored']);

    expect($model->storedTranslationsFor(['en' => ['title' => 'Changed'], 'it' => ['title' => 'Nuovo']]))->toBe(['en' => ['title' => 'Stored']])
        ->and((new FakeTranslatableModel())->storedTranslationsFor(['en' => ['title' => 'x']]))->toBe([]);
});
