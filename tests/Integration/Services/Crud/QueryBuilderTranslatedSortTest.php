<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Casts\Column;
use Laraplate\Core\Casts\ColumnType;
use Laraplate\Core\Casts\ListRequestData;
use Laraplate\Core\Casts\Sort;
use Laraplate\Core\Casts\SortDirection;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Concerns\HasTranslations;
use Laraplate\Core\Services\Crud\QueryBuilder;
use Laraplate\Core\Tests\Fixtures\FakeTranslatableModel;
use Laraplate\Core\Tests\Fixtures\FakeTranslatableModelTranslation;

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

    foreach ([['en' => 'Zeta', 'it' => 'Alfa'], ['en' => 'Beta', 'it' => 'Omega']] as $titles) {
        $record = FakeTranslatableModel::query()->create(['title' => $titles['en']]);

        foreach ($titles as $locale => $title) {
            FakeTranslatableModelTranslation::query()->create([
                'fake_translatable_model_id' => $record->getKey(),
                'locale' => $locale,
                'title' => $title,
            ]);
        }
    }
});

afterEach(function (): void {
    LocaleContext::set('en');
    HasTranslations::resetLocaleCache();
});

/**
 * @return list<int>
 */
function translatedSortIds(string $locale, SortDirection $direction): array
{
    LocaleContext::set($locale);

    $data = (new ReflectionClass(ListRequestData::class))->newInstanceWithoutConstructor();

    foreach (['columns' => [new Column('fake_translatable_models.title', ColumnType::Column)], 'relations' => [], 'sort' => [new Sort('translation.title', $direction)], 'filters' => null] as $property => $value) {
        $reflection = new ReflectionProperty($data, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($data, $value);
    }

    $query = FakeTranslatableModel::query();
    (new QueryBuilder())->prepareQuery($query, $data);

    return $query->get()->map(fn (FakeTranslatableModel $record): int => (int) $record->getKey())->all();
}

it('sorts by the translation of the current locale and not by the first one stored', function (): void {
    expect(translatedSortIds('it', SortDirection::Asc))->toBe([1, 2]);
});

it('reverses the order of the current locale on a descending sort', function (): void {
    expect(translatedSortIds('it', SortDirection::Desc))->toBe([2, 1]);
});

it('binds the sort subquery to one row', function (): void {
    LocaleContext::set('it');
    $query = FakeTranslatableModel::query();
    $data = (new ReflectionClass(ListRequestData::class))->newInstanceWithoutConstructor();

    foreach (['columns' => [], 'relations' => [], 'sort' => [new Sort('translation.title', SortDirection::Asc)], 'filters' => null] as $property => $value) {
        $reflection = new ReflectionProperty($data, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($data, $value);
    }

    (new QueryBuilder())->prepareQuery($query, $data);

    expect(mb_strtolower($query->toSql()))->toContain('limit 1')->and($query->toSql())->toContain('locale');
});
