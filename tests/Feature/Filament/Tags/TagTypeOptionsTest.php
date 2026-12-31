<?php

declare(strict_types=1);

use Laraplate\Core\Filament\Resources\Tags\Schemas\TagTypeOptions;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Tests\Support\RegisteredTagTypes;

beforeEach(function (): void {
    RegisteredTagTypes::peopleAndTopics();
    Tag::factory()->create(['type' => 'genre']);
});

it('offers every registered type in registry order, then the other types in use', function (): void {
    Tag::factory()->create(['type' => 'era']);

    expect(TagTypeOptions::all())->toBe(['people' => 'people', 'topics' => 'topics', 'era' => 'era', 'genre' => 'genre']);
});

it('offers a registered type in use once', function (): void {
    Tag::factory()->create(['type' => 'people']);

    expect(array_keys(TagTypeOptions::all()))->toBe(['people', 'topics', 'genre']);
});

it('offers, while typed, the types that contain it and then what is typed', function (string $search, array $keys): void {
    expect(array_keys(TagTypeOptions::search($search)))->toBe($keys);
})->with([
    'part of a type' => ['pe', ['people', 'pe']],
    'a registered type, spelled otherwise' => ['People', ['people']],
    'a new type' => ['Era', ['era']],
]);

it('offers a typed type as its slug', function (): void {
    expect(array_key_last(TagTypeOptions::search('Musical Instrument')))->toBe('musical-instrument');
});

it('offers every type for an empty search', function (): void {
    expect(TagTypeOptions::search(' '))->toBe(TagTypeOptions::all());
});

it('offers the types in use when none is registered', function (): void {
    RegisteredTagTypes::only();

    expect(TagTypeOptions::all())->toBe(['genre' => 'genre'])
        ->and(TagTypeOptions::search('Era'))->toBe(['era' => 'era']);
});

it('offers nothing but what is typed when no type is registered nor in use', function (): void {
    RegisteredTagTypes::only();
    Tag::query()->update(['type' => null]);

    expect(TagTypeOptions::all())->toBe([])
        ->and(TagTypeOptions::search(''))->toBe([])
        ->and(TagTypeOptions::search('Era'))->toBe(['era' => 'era']);
});
