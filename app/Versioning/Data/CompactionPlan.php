<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning\Data;

/**
 * What a compaction of one record at a cut-off touches (D18): the anchor it keeps whole, the sets before the anchor it
 * deletes, and the stretch after the anchor up to the cut-off it merges.
 */
final readonly class CompactionPlan
{
    /**
     * @param  list<int>  $setsBeforeAnchor
     * @param  list<int>  $stretch  the sets after the anchor up to the cut-off, in revision order
     */
    public function __construct(
        public int $cutoff,
        public int $anchor,
        public array $setsBeforeAnchor,
        public array $stretch,
    ) {}

    /**
     * Nothing to merge and nothing to delete: the cut-off is the anchor and nothing comes before it.
     */
    public function isEmpty(): bool
    {
        return $this->setsBeforeAnchor === [] && $this->stretch === [];
    }
}
