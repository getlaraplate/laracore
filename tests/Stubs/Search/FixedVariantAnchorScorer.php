<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Search\Contracts\IVariantAnchorScorer;
use Override;

/**
 * Anchor scorer double: rates every hit it receives with the same score, or answers null (no scorer available)
 * when built without one, and records the query and hit ids of each call. An empty hit list (the availability
 * probe) is answered `[]` when it has a score or `$availableWhenProbed` is set, else null.
 */
final class FixedVariantAnchorScorer implements IVariantAnchorScorer
{
    /**
     * @var list<array{query: string, ids: list<string>}>
     */
    public array $calls = [];

    public function __construct(private readonly ?float $score = null, private readonly bool $availableWhenProbed = false) {}

    /**
     * @param  list<array{id: string, source: array<string, mixed>, ...}>  $hits
     * @return array<string, float>|null
     */
    #[Override]
    public function score(Model $model, string $query, array $hits): ?array
    {
        $ids = array_map(static fn (array $hit): string => $hit['id'], $hits);
        $this->calls[] = ['query' => $query, 'ids' => $ids];

        if ($hits === []) {
            return $this->score !== null || $this->availableWhenProbed ? [] : null;
        }

        if ($this->score === null) {
            return null;
        }

        return array_fill_keys($ids, $this->score);
    }
}
