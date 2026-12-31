<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\User;
use Laraplate\Core\Tests\Stubs\Filament\TranslatedListing;
use Laraplate\Core\Tests\Stubs\Filament\TranslatedListingsPage;
use Laraplate\Core\Tests\Stubs\Filament\TranslatedListingTranslation;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/**
 * The backoffice picks a content locale, so its lists hold every record, translated or not.
 */
beforeEach(function (): void {
    Schema::create(TranslatedListing::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->string('code');
        $table->timestamps();
        $table->softDeletes();
        $table->boolean('is_deleted')->storedAs('deleted_at IS NOT NULL');
    });
    Schema::create(TranslatedListingTranslation::TABLE, function (Blueprint $table): void {
        $table->id();
        $table->foreignId('translated_listing_id');
        $table->string('locale');
        $table->string('title')->nullable();
        $table->timestamps();
        $table->softDeletes();
        $table->boolean('is_deleted')->storedAs('deleted_at IS NOT NULL');
    });

    Filament::setCurrentPanel('admin');
    LocaleContext::setContentLocale('en');
    $this->actingAs(User::factory()->create());

    $this->english = translatedListing('english', ['en']);
    $this->italian = translatedListing('italian', ['it']);
    $this->both = translatedListing('both', ['en', 'it']);
    $this->none = translatedListing('none', []);
    $this->withdrawn = translatedListing('withdrawn', ['en', 'it']);
    TranslatedListingTranslation::query()
        ->where('translated_listing_id', $this->withdrawn->getKey())
        ->where('locale', 'it')
        ->firstOrFail()
        ->delete();
});

afterEach(function (): void {
    LocaleContext::setContentLocale(null);
    Schema::dropIfExists(TranslatedListingTranslation::TABLE);
    Schema::dropIfExists(TranslatedListing::TABLE);
});

/**
 * @param  list<string>  $locales
 */
function translatedListing(string $code, array $locales): TranslatedListing
{
    $listing = TranslatedListing::query()->create(['code' => $code]);

    foreach ($locales as $locale) {
        TranslatedListingTranslation::query()->create([
            'translated_listing_id' => $listing->getKey(),
            'locale' => $locale,
            'title' => $code . ' in ' . $locale,
        ]);
    }

    return $listing;
}

/**
 * @return list<string>
 */
function shownListings(Testable $page): array
{
    return collect($page->instance()->getTableRecords()->items())
        ->map(static fn (TranslatedListing $listing): string => $listing->code)
        ->values()
        ->all();
}

function translatedListings(): Testable
{
    return Livewire::test(TranslatedListingsPage::class)->loadTable();
}

it('lists the records translated in the chosen language, and not by a translation in the bin', function (): void {
    translatedListings()
        ->filterTable('translations.locale', ['it'])
        ->assertCanSeeTableRecords([$this->italian, $this->both])
        ->assertCanNotSeeTableRecords([$this->english, $this->none, $this->withdrawn])
        ->assertCountTableRecords(2);
});

it('lists once a record translated in several of the chosen languages', function (): void {
    $page = translatedListings()->filterTable('translations.locale', ['en', 'it']);

    expect(shownListings($page))->toEqualCanonicalizing(['english', 'italian', 'both', 'withdrawn']);
});

it('names the chosen languages in the options and in the indicator', function (): void {
    $page = translatedListings()->filterTable('translations.locale', ['it']);
    $filter = $page->instance()->getTable()->getFilter('translations.locale');

    expect($filter->getOptions())->toHaveKey('it', 'it')
        ->and(array_keys($filter->getOptions()))->toBe(LocaleContext::getAvailable())
        ->and($filter->getIndicators())->toHaveCount(1)
        ->and((string) $filter->getIndicators()[0]->getLabel())->toEndWith(': it');
});

it('works together with the search, the sorts and the other filters', function (): void {
    $page = translatedListings()
        ->filterTable('translations.locale', ['en', 'it'])
        ->sortTable('code', 'desc');

    expect(shownListings($page))->toBe(['withdrawn', 'italian', 'english', 'both']);

    $page->searchTable('ital');

    expect(shownListings($page))->toBe(['italian']);

    $page->searchTable('')->filterTable('missing_translation');

    expect(shownListings($page))->toBe(['italian']);
});

it('opens for who kept the filter in session as the position of the language in the list', function (): void {
    $page = Livewire::test(TranslatedListingsPage::class);
    $position = (string) array_search('it', LocaleContext::getAvailable(), true);
    session()->put($page->instance()->getTableFiltersSessionKey(), ['translations' => ['locale' => ['values' => [$position]]]]);

    $page = translatedListings();

    expect(shownListings($page))->toEqualCanonicalizing(['italian', 'both'])
        ->and($page->get('tableFilters.translations.locale.values'))->toBe(['it'])
        ->and(session()->get($page->instance()->getTableFiltersSessionKey())['translations']['locale']['values'])->toBe(['it'])
        ->and($page->instance()->getTable()->getFilter('translations.locale')->getIndicators())->toHaveCount(1);
});

it('drops what is no available language from a filter kept in session', function (): void {
    $page = Livewire::test(TranslatedListingsPage::class);
    session()->put($page->instance()->getTableFiltersSessionKey(), ['translations' => ['locale' => ['values' => ['99', 'xx']]]]);

    $page = translatedListings();

    expect($page->get('tableFilters.translations.locale.values'))->toBe([])
        ->and($page->instance()->getTable()->getFilter('translations.locale')->getActiveCount())->toBe(0);
    $page->assertCountTableRecords(5);
});

it('answers a page left open across the upgrade, whose filter still holds a position', function (): void {
    $position = (string) array_search('it', LocaleContext::getAvailable(), true);

    $page = translatedListings()->set('tableFilters.translations.locale.values', [$position]);

    expect(shownListings($page))->toEqualCanonicalizing(['italian', 'both']);
});
