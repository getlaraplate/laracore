<?php

declare(strict_types=1);

namespace Laraplate\Core\Support;

/**
 * The ceilings of the CRUD read API and of its bulk write (`core.crud.*`), read when asked so a changed config applies at once. A value
 * below 1 or not numeric is replaced by 1 (or by the default when missing), so a wrong setting never switches a cap off.
 */
final class CrudReadCaps
{
    /**
     * Rows one read may ask for, and the roots a tree read without a key returns.
     */
    public static function pageSize(): int
    {
        return self::read('max_page_size', 500);
    }

    /**
     * Versions a history read returns, by default and at most.
     */
    public static function history(): int
    {
        return self::read('max_history', 200);
    }

    /**
     * Rows a facet on a computed attribute may hydrate.
     */
    public static function facetRows(): int
    {
        return self::read('max_facet_rows', 5000);
    }

    /**
     * Ids one bulk write may name.
     */
    public static function bulkIds(): int
    {
        return self::read('bulk_max_ids', 200);
    }

    private static function read(string $key, int $default): int
    {
        $value = config('core.crud.' . $key, $default);

        return max(1, is_numeric($value) ? (int) $value : $default);
    }
}
