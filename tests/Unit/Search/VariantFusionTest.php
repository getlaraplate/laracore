<?php

declare(strict_types=1);

use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;
use Laraplate\Core\Search\Services\VariantFusion;

/**
 * @param  list<string>  $ids
 * @return list<array{id: string, score: float, raw_score: float|null, score_details: array<string, mixed>, source: array<string, mixed>}>
 */
function variantHits(array $ids): array
{
    return array_map(
        static fn (string $id): array => ['id' => $id, 'score' => 0.9, 'raw_score' => 0.9, 'score_details' => ['strategy' => 'x'], 'source' => ['title' => $id]],
        $ids,
    );
}

function variantOptions(float $cap = 0.3, float $threshold = 0.5): VariantFusionOptions
{
    return new VariantFusionOptions(true, 3, 1.0, 0.5, $cap, $threshold, 30);
}

/**
 * @param  array<string, mixed>  $result
 * @return list<string>
 */
function fusedIds(array $result): array
{
    return array_map(static fn (array $hit): string => $hit['id'], $result['hits']);
}

/**
 * @param  array<string, mixed>  $result
 * @return array<string, mixed>
 */
function fusedHit(array $result, string $id): array
{
    foreach ($result['hits'] as $hit) {
        if ($hit['id'] === $id) {
            return $hit;
        }
    }

    throw new RuntimeException("Hit {$id} missing");
}

it('fuses original and variant lists by rank and keeps anchored variant-only hits', function (): void {
    $result = VariantFusion::fuse(
        variantHits(['a', 'b', 'c']),
        'orig',
        [['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits(['c', 'd'])]],
        ['d' => 0.9],
        variantOptions(),
        10,
        10,
        60,
    );

    expect(fusedIds($result))->toBe(['c', 'a', 'b', 'd'])
        ->and(fusedHit($result, 'a')['score'])->toBe(round(1 / 61, 6))
        ->and(fusedHit($result, 'b')['score'])->toBe(round(1 / 62, 6))
        ->and(fusedHit($result, 'c')['score'])->toBe(round(1 / 63 + 0.5 / 61, 6))
        ->and(fusedHit($result, 'd')['score'])->toBe(round(0.5 / 62, 6))
        ->and(fusedHit($result, 'c')['score_details']['found_by'])->toBe(['orig', 'var1'])
        ->and(fusedHit($result, 'd')['score_details']['found_by'])->toBe(['var1'])
        ->and(fusedHit($result, 'd')['score_details']['variant_fusion'])->toBe(['original_rank' => null, 'variant_ranks' => ['var1' => 2], 'anchor' => 0.9])
        ->and(fusedHit($result, 'c')['score_details']['variant_fusion']['original_rank'])->toBe(3)
        ->and(fusedHit($result, 'c')['score_details']['strategy'])->toBe('x')
        ->and(fusedHit($result, 'c')['source'])->toBe(['title' => 'c'])
        ->and($result['admitted'])->toBe([0 => 1]);
});

it('drops a variant-only hit whose anchor is below the threshold', function (): void {
    $result = VariantFusion::fuse(
        variantHits(['a', 'b', 'c']),
        'orig',
        [['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits(['c', 'd'])]],
        ['d' => 0.2],
        variantOptions(),
        10,
        10,
        60,
    );

    expect(fusedIds($result))->toBe(['c', 'a', 'b']);
});

it('drops a variant-only hit with no anchor score', function (): void {
    $result = VariantFusion::fuse(
        variantHits(['a', 'b', 'c']),
        'orig',
        [['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits(['c', 'd'])]],
        [],
        variantOptions(),
        10,
        10,
        60,
    );

    expect(fusedIds($result))->toBe(['c', 'a', 'b']);
});

it('caps the variant-only hits admitted per variant', function (): void {
    $ids = ['v1', 'v2', 'v3', 'v4', 'v5'];
    $result = VariantFusion::fuse(
        [],
        'orig',
        [['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits($ids)]],
        array_fill_keys($ids, 0.8),
        variantOptions(),
        10,
        10,
        60,
    );

    expect(fusedIds($result))->toBe(['v1', 'v2', 'v3'])
        ->and($result['admitted'][0])->toBe(3);
});

it('attributes a hit found by two variants to the variant where it ranks best, counted once', function (): void {
    $result = VariantFusion::fuse(
        variantHits(['a']),
        'orig',
        [
            ['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits(['x', 'y', 'z'])],
            ['variant' => new QueryVariant('var2', 'llm'), 'hits' => variantHits(['z'])],
        ],
        ['x' => 0.9, 'y' => 0.9, 'z' => 0.9],
        variantOptions(),
        10,
        10,
        60,
    );

    expect(fusedHit($result, 'z')['score_details']['found_by'])->toBe(['var1', 'var2'])
        ->and(fusedHit($result, 'z')['score_details']['variant_fusion']['variant_ranks'])->toBe(['var1' => 3, 'var2' => 1])
        ->and($result['admitted'])->toBe([0 => 2, 1 => 1])
        ->and(count($result['hits']))->toBe(4);
});

it('does not count a hit found by the original against the cap', function (): void {
    $ids = ['o1', 'o2', 'o3', 'o4'];
    $result = VariantFusion::fuse(
        variantHits($ids),
        'orig',
        [['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits(['o1', 'o2', 'o3', 'o4', 'n1', 'n2'])]],
        ['n1' => 0.9, 'n2' => 0.9],
        variantOptions(),
        10,
        10,
        60,
    );

    expect(fusedIds($result))->toContain('o1', 'o2', 'o3', 'o4', 'n1', 'n2')
        ->and($result['admitted'])->toBe([0 => 2]);
});

it('returns at most the limit', function (): void {
    $result = VariantFusion::fuse(variantHits(['a', 'b', 'c']), 'orig', [], [], variantOptions(), 2, 2, 60);

    expect($result['hits'])->toHaveCount(2)
        ->and(fusedIds($result))->toBe(['a', 'b']);
});

it('keeps the original order with fused scores when there are no variants', function (): void {
    $result = VariantFusion::fuse(variantHits(['a', 'b']), 'orig', [], [], variantOptions(), 10, 10, 60);

    expect(fusedIds($result))->toBe(['a', 'b'])
        ->and(fusedHit($result, 'a')['score'])->toBe(round(1 / 61, 6))
        ->and(fusedHit($result, 'b')['score_details']['found_by'])->toBe(['orig'])
        ->and($result['admitted'])->toBe([]);
});

it('breaks score ties with original hits first', function (): void {
    // Equal weights give "a" (original rank 1) and "v" (variant rank 1) the same fused score.
    $options = new VariantFusionOptions(true, 3, 1.0, 1.0, 1.0, 0.5, 30);
    $result = VariantFusion::fuse(
        variantHits(['a']),
        'orig',
        [['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits(['v'])]],
        ['v' => 0.9],
        $options,
        10,
        10,
        60,
    );

    expect(fusedIds($result))->toBe(['a', 'v']);
});

it('caps the variant-only hits of a variant in every page-sized chunk of the result', function (): void {
    $variant_ids = ['v1', 'v2', 'v3', 'v4', 'v5', 'v6'];
    $result = VariantFusion::fuse(
        variantHits(['o1', 'o2', 'o3', 'o4', 'o5']),
        'orig',
        [['variant' => new QueryVariant('var1', 'llm'), 'hits' => variantHits($variant_ids)]],
        array_fill_keys($variant_ids, 0.9),
        variantOptions(),
        12,
        2,
        60,
    );
    $ids = fusedIds($result);

    foreach (array_chunk($ids, 2) as $page) {
        expect(count(array_intersect($page, $variant_ids)))->toBeLessThanOrEqual(1);
    }

    expect($ids)->toBe(['o1', 'o2', 'o3', 'o4', 'o5', 'v1', 'v2'])
        ->and($result['admitted'])->toBe([0 => 2]);
});

it('continues after the head with the rest of the original in its own order, scored by its original rank', function (): void {
    $tail = VariantFusion::tail(variantHits(['o1', 'o2', 'o3', 'o4', 'o5']), 'orig', 2, ['o1', 'o2', 'v1', 'o4'], variantOptions(), 60);

    expect(array_map(static fn (array $hit): string => $hit['id'], $tail))->toBe(['o3', 'o5'])
        ->and($tail[1]['score'])->toBe(round(1 / 65, 6))
        ->and($tail[1]['score_details']['found_by'])->toBe(['orig'])
        ->and($tail[1]['score_details']['variant_fusion'])->toBe(['original_rank' => 5, 'variant_ranks' => [], 'anchor' => null]);
});
