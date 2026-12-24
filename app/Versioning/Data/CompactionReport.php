<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning\Data;

/**
 * What a compaction of one record changed (D18): the sets and rows it deleted and the rows it rewrote. All zero when
 * there was nothing to compact.
 */
final readonly class CompactionReport
{
    public function __construct(
        public int $cutoff,
        public int $setsRemoved = 0,
        public int $rowsRemoved = 0,
        public int $rowsRewritten = 0,
    ) {}

    public function changedNothing(): bool
    {
        return $this->setsRemoved === 0 && $this->rowsRemoved === 0 && $this->rowsRewritten === 0;
    }
}
