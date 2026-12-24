<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Services;

use Laraplate\Core\Search\DTOs\QueryVariant;
use Laraplate\Core\Search\DTOs\VariantFusionOptions;

/**
 * Second fusion level: merges the hit list of the original query with the lists of its variants.
 *
 * Each document scores a weighted reciprocal-rank sum over the lists that hold it, the original list
 * weighing `originalWeight` and every variant list `variantWeight`. A document of the original list
 * is always kept. A document found only by variants is kept when its anchor score reaches the
 * threshold, and each variant may contribute at most a capped share of every page. Pure: no model,
 * engine or container.
 *
 * @phpstan-type FusionHit array{id: string, score: float, raw_score?: float|null, score_details?: array<string, mixed>, source: array<string, mixed>}
 * @phpstan-type FusedHit array{id: string, score: float, raw_score: float|null, score_details: array<string, mixed>, source: array<string, mixed>}
 */
final class VariantFusion
{
    /**
     * @param  list<FusionHit>  $original
     * @param  array<int, array{variant: QueryVariant, hits: list<FusionHit>}>  $variants
     * @param  array<string, float>  $anchorScores
     * @param  int  $pageSize  the result positions of one page: walking the fused order, each consecutive chunk of
     *                         `$pageSize` positions admits at most `max(1, floor(perVariantCap * pageSize))` variant-only
     *                         documents per variant; a document over its variant's share of the chunk is left out
     * @return array{hits: list<FusedHit>, admitted: array<int, int>} `admitted` counts the whole result, per variant
     */
    public static function fuse(
        array $original,
        string $originalQuery,
        array $variants,
        array $anchorScores,
        VariantFusionOptions $options,
        int $limit,
        int $pageSize,
        int $rrfK,
    ): array {
        if ($limit < 1) {
            return ['hits' => [], 'admitted' => []];
        }

        /** @var array<string, array{hit: FusionHit, score: float, original_rank: int|null, variant_ranks: array<int, int>, order: int}> $documents */
        $documents = [];

        foreach ($original as $position => $hit) {
            $key = (string) $hit['id'];

            if (isset($documents[$key])) {
                continue;
            }

            $documents[$key] = [
                'hit' => $hit,
                'score' => $options->originalWeight / ($rrfK + $position + 1),
                'original_rank' => $position + 1,
                'variant_ranks' => [],
                'order' => count($documents),
            ];
        }

        foreach (array_values($variants) as $index => $entry) {
            foreach ($entry['hits'] as $position => $hit) {
                $key = (string) $hit['id'];

                if (isset($documents[$key]['variant_ranks'][$index])) {
                    continue;
                }

                if (! isset($documents[$key])) {
                    $documents[$key] = [
                        'hit' => $hit,
                        'score' => 0.0,
                        'original_rank' => null,
                        'variant_ranks' => [],
                        'order' => count($documents),
                    ];
                }

                $documents[$key]['score'] += $options->variantWeight / ($rrfK + $position + 1);
                $documents[$key]['variant_ranks'][$index] = $position + 1;
            }
        }

        $candidates = [];

        foreach ($documents as $key => $document) {
            if ($document['original_rank'] === null && ($anchorScores[$key] ?? -INF) < $options->anchorThreshold) {
                continue;
            }

            $candidates[$key] = $document;
        }

        uasort($candidates, static function (array $left, array $right): int {
            return [$right['score'], $left['original_rank'] === null ? 1 : 0, min($left['variant_ranks'] ?: [PHP_INT_MAX]), $left['order']]
                <=> [$left['score'], $right['original_rank'] === null ? 1 : 0, min($right['variant_ranks'] ?: [PHP_INT_MAX]), $right['order']];
        });

        $pageSize = max(1, $pageSize);
        $capPerVariant = max(1, (int) floor($options->perVariantCap * $pageSize));
        $admitted = [];

        /** @var array<int, array<int, int>> $admittedInPage */
        $admittedInPage = [];
        $hits = [];

        foreach ($candidates as $key => $document) {
            if ($limit <= count($hits)) {
                break;
            }

            if ($document['original_rank'] === null) {
                $owner = self::bestVariant($document['variant_ranks']);
                $chunk = intdiv(count($hits), $pageSize);

                if (($admittedInPage[$chunk][$owner] ?? 0) >= $capPerVariant) {
                    continue;
                }

                $admittedInPage[$chunk][$owner] = ($admittedInPage[$chunk][$owner] ?? 0) + 1;
                $admitted[$owner] = ($admitted[$owner] ?? 0) + 1;
            }

            $hits[] = self::build((string) $key, $document, $originalQuery, $variants, $anchorScores);
        }

        ksort($admitted);

        return ['hits' => $hits, 'admitted' => $admitted];
    }

    /**
     * The original hits after the fused head, in their own order, without the documents the head already holds.
     * Each one is scored as the original list alone scores it (`originalWeight / (rrfK + rank)`, the rank in the
     * whole original list) and annotated like a fused hit that only the original found.
     *
     * @param  list<FusionHit>  $original  the whole original list, the part fused into the head included
     * @param  int  $depth  how many hits of `$original` the head was fused from
     * @param  list<string>  $headIds
     * @return list<FusedHit>
     */
    public static function tail(array $original, string $originalQuery, int $depth, array $headIds, VariantFusionOptions $options, int $rrfK): array
    {
        $seen = array_fill_keys($headIds, true);
        $hits = [];

        foreach (array_slice($original, max(0, $depth), null, true) as $position => $hit) {
            $key = (string) $hit['id'];

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $hits[] = self::build($key, [
                'hit' => $hit,
                'score' => $options->originalWeight / ($rrfK + $position + 1),
                'original_rank' => $position + 1,
                'variant_ranks' => [],
                'order' => count($hits),
            ], $originalQuery, [], []);
        }

        return $hits;
    }

    /**
     * The variant where the document ranks best; the earliest variant wins a tie.
     *
     * @param  array<int, int>  $variantRanks
     */
    private static function bestVariant(array $variantRanks): int
    {
        $best = null;

        foreach ($variantRanks as $index => $rank) {
            if ($best === null || $rank < $variantRanks[$best]) {
                $best = $index;
            }
        }

        return (int) $best;
    }

    /**
     * @param  array{hit: FusionHit, score: float, original_rank: int|null, variant_ranks: array<int, int>, order: int}  $document
     * @param  array<int, array{variant: QueryVariant, hits: list<FusionHit>}>  $variants
     * @param  array<string, float>  $anchorScores
     * @return FusedHit
     */
    private static function build(string $key, array $document, string $originalQuery, array $variants, array $anchorScores): array
    {
        $hit = $document['hit'];
        $foundBy = $document['original_rank'] === null ? [] : [$originalQuery];
        $ranks = [];

        foreach (array_values($variants) as $index => $entry) {
            if (isset($document['variant_ranks'][$index])) {
                $foundBy[] = $entry['variant']->query;
                $ranks[$entry['variant']->query] = $document['variant_ranks'][$index];
            }
        }

        return [
            'id' => $hit['id'],
            'score' => round($document['score'], 6),
            'raw_score' => $hit['raw_score'] ?? null,
            'score_details' => [
                ...($hit['score_details'] ?? []),
                'found_by' => $foundBy,
                'variant_fusion' => [
                    'original_rank' => $document['original_rank'],
                    'variant_ranks' => $ranks,
                    'anchor' => $anchorScores[$key] ?? null,
                ],
            ],
            'source' => $hit['source'],
        ];
    }
}
