<?php

declare(strict_types=1);

use Laraplate\Core\Filament\Resources\Tags\Pages\ListTags;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

/**
 * @param  array<string, array{string, string}>  $translations  name and slug by locale, the only ones the tag gets
 */
function tagToSearch(int $id, ?string $type, array $translations): Tag
{
    $tag = Tag::factory()->create(['id' => $id, 'type' => $type]);

    foreach ($translations as $locale => [$name, $slug]) {
        $tag->setTranslation($locale, ['name' => $name, 'slug' => $slug]);
    }

    $tag->translations()->whereNotIn('locale', array_keys($translations))->forceDelete();

    return $tag;
}

beforeEach(function (): void {
    // The page is read in German; the default language is English. By the slug shown: apfel, ernte-zeit, zebra.
    $this->harvest = tagToSearch(4711, 'season', ['en' => ['Harvest', 'autumn-crop'], 'de' => ['Ernte', 'ernte-zeit']]);
    $this->zebra = tagToSearch(5822, 'animal', ['en' => ['Zebra', 'zebra']]);
    $this->apple = tagToSearch(6933, 'fruit', ['en' => ['Apple', 'zz-apple'], 'de' => ['Apfel', 'apfel'], 'it' => ['Mela', 'mela']]);
    $this->apple->translations()->where('locale', 'it')->sole()->delete();

    LocaleContext::setContentLocale('de');
    HttpContext::panelActorWithoutApproval(new Tag, ['select', 'update']);
});

it('finds a tag from the search of the page', function (string $search, array $found): void {
    $all = ['harvest', 'zebra', 'apple'];
    $records = fn (array $names): array => array_map(fn (string $name): Tag => $this->{$name}, array_values($names));

    Livewire::test(ListTags::class)
        ->loadTable()
        ->searchTable($search)
        ->assertCanSeeTableRecords($records($found), inOrder: true)
        ->assertCanNotSeeTableRecords($records(array_diff($all, $found)))
        ->assertCountTableRecords(count($found));
})->with([
    'its name in the language of the page' => ['ernte', ['harvest']],
    'its name in another language' => ['HARVEST', ['harvest']],
    'its slug in the language of the page' => ['ernte-zeit', ['harvest']],
    'its slug in another language' => ['autumn-crop', ['harvest']],
    'its name in the only language it has' => ['zebra', ['zebra']],
    'its id' => ['4711', ['harvest']],
    'its type' => ['season', ['harvest']],
    'words of two columns' => ['harvest season', ['harvest']],
    'words of two tags' => ['harvest fruit', []],
    'a word of more tags, in the order of the list' => ['z', ['apple', 'harvest', 'zebra']],
    'a word that is nowhere' => ['nowhere', []],
    'the name of a deleted translation' => ['mela', []],
    'a percent sign, which is not a wildcard' => ['%', []],
    'an underscore, which is not a wildcard' => ['har_est', []],
]);

it('finds a tag from the search of a column', function (string $column, string $search, array $found): void {
    $records = fn (array $names): array => array_map(fn (string $name): Tag => $this->{$name}, array_values($names));

    Livewire::test(ListTags::class)
        ->loadTable()
        ->searchTableColumns([$column => $search])
        ->assertCanSeeTableRecords($records($found), inOrder: true)
        ->assertCountTableRecords(count($found));
})->with([
    'name' => ['name', 'harvest', ['harvest']],
    'name, not the slug' => ['name', 'autumn', []],
    'slug' => ['slug', 'autumn', ['harvest']],
    'slug, not the name' => ['slug', 'harvest', []],
    'id' => ['id', '58', ['zebra']],
    'type' => ['type', 'fru', ['apple']],
]);

it('searches together with another sort, a filter and the reorder mode', function (): void {
    $this->zebra->newQuery()->whereKey($this->zebra->getKey())->toBase()->update(['created_at' => now()->subYears(2)]);

    $page = Livewire::test(ListTags::class)
        ->loadTable()
        ->toggleAllTableColumns()
        ->searchTable('z')
        ->searchTableColumns(['slug' => 'z']);

    $page->assertCanSeeTableRecords([$this->apple, $this->harvest, $this->zebra], inOrder: true);
    $page->sortTable('id', 'desc')->assertCanSeeTableRecords([$this->apple, $this->zebra, $this->harvest], inOrder: true);
    $page->sortTable('order_column', 'asc')->assertCanSeeTableRecords([$this->harvest, $this->zebra, $this->apple], inOrder: true);

    $page->sortTable()
        ->filterTable('created_at', 'year')
        ->assertCanSeeTableRecords([$this->apple, $this->harvest], inOrder: true)
        ->assertCanNotSeeTableRecords([$this->zebra]);

    $page->removeTableFilters()
        ->searchTable('z')
        ->call('toggleTableReordering')
        ->assertCanSeeTableRecords([$this->harvest, $this->zebra, $this->apple], inOrder: true);
});
