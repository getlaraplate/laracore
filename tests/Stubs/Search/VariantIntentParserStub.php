<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Laraplate\Core\Search\Contracts\IQueryIntentParser;
use Override;

/**
 * Intent parser double that proposes the variants, the expansion and the date range the test gives it.
 */
final readonly class VariantIntentParserStub implements IQueryIntentParser
{
    /**
     * @param  list<array{query: string, source: string}>  $variants
     * @param  array<string, string>|null  $dateRange
     */
    public function __construct(
        private array $variants = [],
        private ?string $expanded = null,
        private ?array $dateRange = null,
    ) {}

    /**
     * @return array{keywords: list<string>, date_range: ?array<string, string>, recent: bool, variants: list<array{query: string, source: string}>, query: array{expanded: string}}
     */
    #[Override]
    public function parse(string $query): array
    {
        return [
            'keywords' => [],
            'date_range' => $this->dateRange,
            'recent' => false,
            'variants' => $this->variants,
            'query' => ['expanded' => $this->expanded ?? $query],
        ];
    }
}
