<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Rates how pertinent hits are to the original query, so a hit found only by a query variant is admitted
 * to the fused ranking only when it is pertinent to what the user typed.
 *
 * An implementation must not throw for an unavailable backend: it returns null instead. The search asks first
 * with an empty hit list, before any variant runs: an available scorer answers `[]`, an unavailable one null,
 * and then no variant runs. A null for real hits later leaves the original result unfused.
 */
interface IVariantAnchorScorer
{
    /**
     * @param  list<array{id: string, source: array<string, mixed>, ...}>  $hits
     * @return array<string, float>|null scores in [0, 1] keyed by hit id (`[]` for an empty `$hits` when available), or null when no scorer is available
     */
    public function score(Model $model, string $query, array $hits): ?array;
}
