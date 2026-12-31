<?php

declare(strict_types=1);

use Filament\Forms\Components\Select;
use Laraplate\Core\Filament\Resources\Tags\Pages\CreateTag;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Tests\Support\HttpContext;
use Laraplate\Core\Tests\Support\RegisteredTagTypes;
use Livewire\Livewire;

beforeEach(function (): void {
    RegisteredTagTypes::peopleAndTopics();
    HttpContext::panelActorWithoutApproval(new Tag, ['select', 'insert']);
});

it('offers the registered tag types and the types already in use', function (): void {
    Tag::factory()->create(['type' => 'genre']);
    Tag::factory()->create(['type' => 'musical-instrument']);

    Livewire::test(CreateTag::class)
        ->assertFormFieldExists('type', static fn (Select $field): bool => ['people', 'topics', 'genre', 'musical-instrument'] === array_keys($field->getOptions()));
});

it('offers, while the type is typed, the types in use that contain it and what is typed as a slug', function (string $search, array $results): void {
    Tag::factory()->create(['type' => 'genre']);
    Tag::factory()->create(['type' => 'musical-instrument']);

    Livewire::test(CreateTag::class)
        ->assertFormFieldExists('type', static fn (Select $field): bool => $results === $field->getSearchResults($search));
})->with([
    'part of a type in use' => ['Instr', ['musical-instrument' => 'musical-instrument', 'instr' => 'instr']],
    'a type in use, spelled otherwise' => ['Musical Instrument', ['musical-instrument' => 'musical-instrument']],
    'a new type' => ['Era', ['era' => 'era']],
]);

it('saves a new type picked from the search as its slug', function (): void {
    Livewire::test(CreateTag::class)
        ->fillForm([
            'name' => 'Baroque',
            'slug' => 'baroque',
            'type' => 'era',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Tag::getWithType('era')->sole()->name)->toBe('Baroque');
});

it('lets the first type be typed when none is registered nor in use', function (): void {
    RegisteredTagTypes::only();

    Livewire::test(CreateTag::class)
        ->assertFormFieldExists('type', static fn (Select $field): bool => $field->getOptions() === [] && $field->getSearchResults('Era') === ['era' => 'era'])
        ->fillForm([
            'name' => 'Baroque',
            'slug' => 'baroque',
            'type' => 'era',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Tag::query()->sole()->type)->toBe('era');
});

it('says that a type can be typed when there is none to pick, in the language of the page', function (string $locale, string $message): void {
    app()->setLocale($locale);
    RegisteredTagTypes::only();

    Livewire::test(CreateTag::class)
        ->assertFormFieldExists('type', static fn (Select $field): bool => $message === $field->getNoOptionsMessage());
})->with([
    'de' => ['de', 'Noch kein Typ vorhanden: Namen eingeben, um einen hinzuzufügen.'],
    'en' => ['en', 'No type yet: type a name to add one.'],
    'es' => ['es', 'Todavía no hay ningún tipo: escribe un nombre para añadir uno.'],
    'it' => ['it', 'Ancora nessun tipo: scrivi un nome per aggiungerne uno.'],
    'sl' => ['sl', 'Vrst še ni: vpišite ime, da dodate prvo.'],
]);
