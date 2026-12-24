<?php

declare(strict_types=1);

use Laraplate\Core\Search\Support\RerankerTexts;
use Laraplate\Core\Tests\Stubs\Search\FusionFixtureSearchBuilder;
use Laraplate\Core\Tests\Stubs\Search\FusionFixtureSearchModel;
use Laraplate\Core\Tests\Stubs\Search\FusionFixtureTranslatedSearchModel;

beforeEach(function (): void {
    FusionFixtureTranslatedSearchModel::reset();
});

it('takes the texts the model provides, keyed by hit id, in the given locale', function (): void {
    $row = FusionFixtureSearchBuilder::RANKINGS['keyword'][0];
    $hits = [['id' => $row['id'], 'source' => []]];

    $texts = RerankerTexts::forHits(new FusionFixtureTranslatedSearchModel(), $hits, 'it');

    expect($texts)->toBe([(string) $row['id'] => $row['title']])
        ->and(FusionFixtureTranslatedSearchModel::$requestedLocales)->toBe(['it']);
});

it('reads title and body from the hit source when the model provides no text', function (): void {
    $hits = [
        ['id' => 1, 'source' => ['title' => ' Bike ', 'body' => 'Electric ']],
        ['id' => 2, 'source' => ['name' => 'Helmet', 'description' => 'Safe']],
        ['id' => 3, 'source' => ['title' => 'Only title']],
    ];

    expect(RerankerTexts::forHits(new FusionFixtureSearchModel(), $hits, 'en'))->toBe([
        '1' => 'Bike  Electric',
        '2' => 'Helmet Safe',
        '3' => 'Only title',
    ]);
});

it('falls back to the source for an id the model gave no text and leaves out ids with no text at all', function (): void {
    $row = FusionFixtureSearchBuilder::RANKINGS['keyword'][0];
    $hits = [
        ['id' => $row['id'], 'source' => []],
        ['id' => 9001, 'source' => ['title' => 'From source']],
        ['id' => 9002, 'source' => ['title' => '  ', 'tags' => ['x']]],
    ];

    expect(RerankerTexts::forHits(new FusionFixtureTranslatedSearchModel(), $hits, 'en'))->toBe([
        (string) $row['id'] => $row['title'],
        '9001' => 'From source',
    ]);
});
