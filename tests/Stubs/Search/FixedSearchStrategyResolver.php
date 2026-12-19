<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Laraplate\Core\Search\Contracts\IQueryIntentParser;
use Laraplate\Core\Search\Contracts\IReranker;
use Laraplate\Core\Search\Contracts\ISearchPlanner;
use Laraplate\Core\Search\Contracts\ISearchStrategyResolver;
use Laraplate\Core\Search\Contracts\ITextEmbedder;
use Laraplate\Core\Search\DTOs\SearchStrategy;
use Laraplate\Core\Search\Enums\SearchMode;
use Laraplate\Core\Search\Services\FallbackSearchPlanner;
use Laraplate\Core\Search\Services\HeuristicReranker;
use Laraplate\Core\Search\Services\SimpleQueryIntentParser;
use Override;

/**
 * Resolver double for tests: hands the same components back whatever the mode, optionally a `Deep` set of its own.
 */
final class FixedSearchStrategyResolver implements ISearchStrategyResolver
{
    public function __construct(
        private readonly ISearchPlanner $planner = new FallbackSearchPlanner,
        private readonly IQueryIntentParser $intent_parser = new SimpleQueryIntentParser,
        private readonly IReranker $reranker = new HeuristicReranker,
        private readonly ?ITextEmbedder $embedder = null,
        private readonly ?SearchStrategy $deep = null,
    ) {}

    #[Override]
    public function resolve(SearchMode $mode): SearchStrategy
    {
        if ($mode === SearchMode::Deep && $this->deep instanceof SearchStrategy) {
            return $this->deep;
        }

        return new SearchStrategy(
            applied_mode: SearchMode::Fast,
            planner: $this->planner,
            reranker: $this->reranker,
            intent_parser: $this->intent_parser,
            embedder: $this->embedder,
        );
    }
}
