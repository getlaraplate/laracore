<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\DTOs;

/**
 * A rewording of the user's query that a search runs beside the original, and who proposed it.
 */
final readonly class QueryVariant
{
    public function __construct(
        public string $query,
        public string $source,
    ) {}

    /**
     * Read the variants of an intent: trimmed, without empty queries, without the original query and
     * without a query already kept (compared lowercased with whitespace collapsed), at most `$max`.
     *
     * @param  mixed  $raw  expected `list<array{query: string, source?: string}>`; anything else gives an empty list
     * @return list<QueryVariant>
     */
    public static function listFrom(mixed $raw, string $original, int $max): array
    {
        if (! is_array($raw) || $max < 1) {
            return [];
        }

        $seen = [self::comparable($original) => true];
        $variants = [];

        foreach ($raw as $item) {
            if (! is_array($item) || ! isset($item['query']) || ! is_string($item['query'])) {
                continue;
            }

            $query = mb_trim((string) preg_replace('/\s+/u', ' ', $item['query']));

            if ($query === '' || isset($seen[self::comparable($query)])) {
                continue;
            }

            $seen[self::comparable($query)] = true;
            $source = isset($item['source']) && is_string($item['source']) && $item['source'] !== '' ? $item['source'] : 'unknown';
            $variants[] = new self($query, $source);

            if ($max <= count($variants)) {
                break;
            }
        }

        return $variants;
    }

    private static function comparable(string $query): string
    {
        return mb_strtolower(mb_trim((string) preg_replace('/\s+/u', ' ', $query)));
    }
}
