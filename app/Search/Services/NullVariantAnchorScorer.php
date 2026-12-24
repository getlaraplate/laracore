<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Services;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Override;

/**
 * The default anchor scorer: none is available, so variant-only hits are never rated.
 */
final readonly class NullVariantAnchorScorer implements IVariantAnchorScorer
{
    #[Override]
    public function score(Model $model, string $query, array $hits): ?array
    {
        return null;
    }
}
