<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\DTOs;

/**
 * How a search fuses the original query with its variants, read from the `core.search.variants.*` settings.
 *
 * `depth` is how many hits of each list the fusion sees, the same for every page: each variant fetches that
 * many, and the first that many of the original are fused with them.
 */
final readonly class VariantFusionOptions
{
    public function __construct(
        public bool $enabled,
        public int $maxVariants,
        public float $originalWeight,
        public float $variantWeight,
        public float $perVariantCap,
        public float $anchorThreshold,
        public int $depth,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            (bool) config('core.search.variants.enabled', false),
            (int) self::number('max', 3.0),
            self::number('original_weight', 1.0),
            self::number('variant_weight', 0.5),
            self::number('per_variant_cap', 0.3),
            self::number('anchor_threshold', 0.5),
            max(1, (int) self::number('depth', 30.0)),
        );
    }

    private static function number(string $name, float $default): float
    {
        $value = config('core.search.variants.' . $name, $default);

        return is_numeric($value) ? (float) $value : $default;
    }
}
