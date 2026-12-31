<?php

declare(strict_types=1);

use Laraplate\Core\Filament\Resources\Tags\Pages\CreateTag;
use Laraplate\Core\Filament\Resources\Tags\Pages\EditTag;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Tests\Support\HttpContext;
use Livewire\Livewire;

it('creates a tag with its translated fields, last in the list', function (): void {
    $first = Tag::factory()->create();
    HttpContext::panelActorWithoutApproval(new Tag, ['select', 'insert']);

    Livewire::test(CreateTag::class)
        ->assertFormFieldHidden('order_column')
        ->assertFormFieldDoesNotExist('is_deleted')
        ->fillForm(['name' => 'Created', 'slug' => 'created'])
        ->call('create')
        ->assertHasNoFormErrors();

    $created = Tag::query()->whereKeyNot($first->getKey())->sole();

    expect($created->name)->toBe('Created')
        ->and($created->slug)->toBe('created')
        ->and($created->order_column)->toBe($first->fresh()->order_column + 1);
});

it('edits the translation of the content locale and the position, and leaves the other translations alone', function (): void {
    $tag = Tag::factory()->create();
    $tag->setTranslation('en', ['name' => 'English', 'slug' => 'english']);
    $tag->setTranslation('de', ['name' => 'Deutsch', 'slug' => 'deutsch']);
    LocaleContext::setContentLocale('de');
    HttpContext::panelActorWithoutApproval(new Tag, ['select', 'update']);

    Livewire::test(EditTag::class, ['record' => $tag->getKey()])
        ->assertFormSet(['name' => 'Deutsch', 'slug' => 'deutsch'])
        ->assertFormFieldVisible('order_column')
        ->fillForm(['name' => 'Bearbeitet', 'slug' => 'bearbeitet', 'order_column' => 7])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($tag->getTranslation('de', false)->fresh()->only(['name', 'slug']))->toBe(['name' => 'Bearbeitet', 'slug' => 'bearbeitet'])
        ->and($tag->getTranslation('en', false)->fresh()->only(['name', 'slug']))->toBe(['name' => 'English', 'slug' => 'english'])
        ->and($tag->fresh()->order_column)->toBe(7);
});

it('explains the position in the language of the page', function (string $locale, string $help): void {
    app()->setLocale($locale);
    $tag = Tag::factory()->create();
    HttpContext::panelActorWithoutApproval(new Tag, ['select', 'update']);

    Livewire::test(EditTag::class, ['record' => $tag->getKey()])->assertSee($help);
})->with([
    'de' => ['de', 'bei Gleichstand kommt das ältere Tag zuerst'],
    'en' => ['en', 'on a tie the older tag comes first'],
    'es' => ['es', 'en caso de empate va primero la etiqueta más antigua'],
    'it' => ['it', 'a parità viene prima il tag più vecchio'],
    'sl' => ['sl', 'pri enakosti je prva starejša oznaka'],
]);
