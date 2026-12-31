<?php

declare(strict_types=1);

use Laraplate\Core\Services\TagTypeDefinition;
use Laraplate\Core\Services\TagTypeRegistry;

it('lets a module register its own type and replace one', function (): void {
    $registry = new TagTypeRegistry;
    $registry->register(new TagTypeDefinition('topics', 'app.tag_types.topics', 'heroicon-o-hashtag', 'Hash'));
    $registry->register(new TagTypeDefinition('events', 'app.tag_types.events', 'heroicon-o-calendar', 'Calendar'));
    $registry->register(new TagTypeDefinition('Brands', 'app.tag_types.brands', 'heroicon-o-star', 'Star'));
    $registry->register(new TagTypeDefinition('topics', 'app.tag_types.topics', 'heroicon-o-bookmark', 'Bookmark'));

    $all = $registry->all();

    expect(array_map(static fn (TagTypeDefinition $d): string => $d->type, $all))->toBe(['topics', 'events', 'brands'])
        ->and($all[0]->heroicon)->toBe('heroicon-o-bookmark');
});

it('resolves icons and letters', function (): void {
    $registry = new TagTypeRegistry;
    $registry->register(new TagTypeDefinition('search', 'app.tag_types.search', 'heroicon-o-magnifying-glass', 'Search'));

    expect($registry->heroiconFor('Search'))->toBe('heroicon-o-magnifying-glass')
        ->and($registry->heroiconFor(null))->toBe('heroicon-o-tag')
        ->and($registry->heroiconFor('musical-instrument'))->toBeNull()
        ->and($registry->letterFor('musical-instrument'))->toBe('M')
        ->and($registry->letterFor('search'))->toBeNull()
        ->and($registry->letterFor(null))->toBeNull();
});
