<?php

declare(strict_types=1);

use Filament\Tables\Columns\TextColumn;
use Laraplate\Core\Filament\Resources\Tags\Pages\ListTags;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Tests\Support\HttpContext;
use Laraplate\Core\Tests\Support\RegisteredTagTypes;
use Livewire\Livewire;

beforeEach(function (): void {
    RegisteredTagTypes::peopleAndTopics();
    HttpContext::panelActorWithoutApproval(new Tag, ['select']);

    $this->people = Tag::factory()->create(['type' => 'people']);
    $this->genre = Tag::factory()->create(['type' => 'genre']);
    $this->untyped = Tag::factory()->create(['type' => null]);
});

/**
 * Whether the cell shows the icon, told by the path data of the heroicon whatever attributes the cell adds.
 */
function tagTypeCellShowsIcon(TextColumn $column, string $icon): bool
{
    preg_match('/ d="([^"]+)"/', svg($icon)->contents(), $matches);

    return str_contains($column->toEmbeddedHtml(), $matches[1]);
}

it('renders the type column for a registered type, an unregistered type and no type', function (): void {
    Livewire::test(ListTags::class)
        ->loadTable()
        ->assertCanSeeTableRecords([$this->people, $this->genre, $this->untyped])
        ->assertTableColumnStateSet('type', 'people', $this->people)
        ->assertTableColumnStateSet('type', 'genre', $this->genre)
        ->assertTableColumnStateSet('type', 'No type', $this->untyped);
});

it('renders the registered icon, the generic icon for no type and a letter for an unregistered type', function (): void {
    Livewire::test(ListTags::class)
        ->loadTable()
        ->assertTableColumnExists('type', static fn (TextColumn $column): bool => tagTypeCellShowsIcon($column, 'heroicon-o-users'), $this->people)
        ->assertTableColumnExists('type', static fn (TextColumn $column): bool => ! str_contains($column->toEmbeddedHtml(), '<svg') && str_contains($column->toEmbeddedHtml(), 'G genre'), $this->genre)
        ->assertTableColumnExists('type', static fn (TextColumn $column): bool => tagTypeCellShowsIcon($column, 'heroicon-o-tag') && str_contains($column->toEmbeddedHtml(), 'No type'), $this->untyped);
});

it('renders a letter for every type when none is registered', function (): void {
    RegisteredTagTypes::only();

    Livewire::test(ListTags::class)
        ->loadTable()
        ->assertTableColumnExists('type', static fn (TextColumn $column): bool => ! str_contains($column->toEmbeddedHtml(), '<svg') && str_contains($column->toEmbeddedHtml(), 'P people'), $this->people)
        ->assertTableColumnExists('type', static fn (TextColumn $column): bool => tagTypeCellShowsIcon($column, 'heroicon-o-tag') && str_contains($column->toEmbeddedHtml(), 'No type'), $this->untyped);
});

it('names a tag with no type in the language of the page', function (string $locale, string $label): void {
    app()->setLocale($locale);

    Livewire::test(ListTags::class)
        ->loadTable()
        ->assertTableColumnStateSet('type', $label, $this->untyped);
})->with([
    'de' => ['de', 'Kein Typ'],
    'es' => ['es', 'Sin tipo'],
    'it' => ['it', 'Nessun tipo'],
    'sl' => ['sl', 'Brez vrste'],
]);
