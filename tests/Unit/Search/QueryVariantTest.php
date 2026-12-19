<?php

declare(strict_types=1);

use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;

it('keeps the distinct non-empty variants and drops the original and duplicates', function (): void {
    $variants = QueryVariant::listFrom([
        ['query' => ' E-bike ', 'source' => 'model'],
        ['query' => 'bici elettrica'],
        ['query' => 'e-bike'],
        ['query' => ''],
        ['query' => 'pedalata assistita', 'source' => 'model'],
    ], 'Bici  Elettrica', 3);

    expect(array_map(static fn (QueryVariant $variant): string => $variant->query, $variants))->toBe(['E-bike', 'pedalata assistita'])
        ->and(array_map(static fn (QueryVariant $variant): string => $variant->source, $variants))->toBe(['model', 'model']);
});

it('gives a variant without a source the source unknown', function (): void {
    expect(QueryVariant::listFrom([['query' => 'bici']], 'x', 3)[0]->source)->toBe('unknown');
});

it('returns an empty list for a raw value that is not a list', function (): void {
    expect(QueryVariant::listFrom('not a list', 'x', 3))->toBe([]);
});

it('keeps at most the given number of variants', function (): void {
    $raw = array_map(static fn (string $query): array => ['query' => $query], ['a1', 'b2', 'c3', 'd4', 'e5']);

    $variants = QueryVariant::listFrom($raw, 'x', 2);

    expect(array_map(static fn (QueryVariant $variant): string => $variant->query, $variants))->toBe(['a1', 'b2']);
});

it('reads the fusion options with their defaults', function (): void {
    $options = VariantFusionOptions::fromConfig();

    expect($options->enabled)->toBeFalse()
        ->and($options->maxVariants)->toBe(3)
        ->and($options->originalWeight)->toBe(1.0)
        ->and($options->variantWeight)->toBe(0.5)
        ->and($options->perVariantCap)->toBe(0.3)
        ->and($options->anchorThreshold)->toBe(0.5)
        ->and($options->depth)->toBe(30);
});

it('reads the fusion options from config, numeric strings included', function (): void {
    config([
        'core.search.variants.enabled' => true,
        'core.search.variants.max' => '4',
        'core.search.variants.variant_weight' => '0.25',
    ]);

    $options = VariantFusionOptions::fromConfig();

    expect($options->enabled)->toBeTrue()
        ->and($options->maxVariants)->toBe(4)
        ->and($options->variantWeight)->toBe(0.25);
});

it('reads the fusion depth from config, at least 1 and the default when not numeric', function (int|string $configured, int $expected): void {
    config(['core.search.variants.depth' => $configured]);

    expect(VariantFusionOptions::fromConfig()->depth)->toBe($expected);
})->with([
    'numeric string' => ['12', 12],
    'zero' => [0, 1],
    'negative' => [-5, 1],
    'not numeric' => ['deep', 30],
]);
