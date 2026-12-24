<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\DTOs;

use Laraplate\Core\Search\Contracts\IQueryIntentParser;
use Laraplate\Core\Search\Contracts\IReranker;
use Laraplate\Core\Search\Contracts\ISearchPlanner;
use Laraplate\Core\Search\Contracts\ITextEmbedder;
use Laraplate\Core\Search\Enums\SearchMode;

/**
 * The coherent set of components one search runs with, as decided by an {@see \Laraplate\Core\Search\Contracts\ISearchStrategyResolver}.
 *
 * Built as a whole so an incoherent mixture cannot be assembled by accident, and so the caller has what it needs to
 * fill the response meta. A null embedder means the vector stage is skipped.
 */
final readonly class SearchStrategy
{
    public function __construct(
        public SearchMode $applied_mode,
        public ISearchPlanner $planner,
        public IReranker $reranker,
        public IQueryIntentParser $intent_parser,
        public ?ITextEmbedder $embedder = null,
        public int $max_retries = 0,
        public ?string $degraded_reason = null,
    ) {}
}
