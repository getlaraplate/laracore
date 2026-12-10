<?php

declare(strict_types=1);

namespace Modules\Core\Search\Support;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Cache\CacheManager;

/**
 * Remembers which search indexes are known to exist, so a save does not pay an engine round trip.
 *
 * The answer lives in a static array (per process) backed by a cache entry with a TTL
 * (`scout.index_exists_ttl_seconds`). Creating or deleting an index, and every queued job,
 * flush it: the static array and the cache entries of the indexes this process has seen.
 */
final class IndexExistenceMemo
{
    /**
     * @var array<string, true>
     */
    private static array $known = [];

    public static function known(string $index): bool
    {
        if (isset(self::$known[$index])) {
            return true;
        }

        if (Cache::get(self::cacheKey($index)) === true) {
            self::$known[$index] = true;

            return true;
        }

        return false;
    }

    public static function remember(string $index): void
    {
        self::$known[$index] = true;

        Cache::put(self::cacheKey($index), true, self::ttlSeconds());
    }

    public static function flush(): void
    {
        foreach (array_keys(self::$known) as $index) {
            Cache::forget(self::cacheKey($index));
        }

        self::$known = [];
    }

    private static function cacheKey(string $index): string
    {
        return CacheManager::key('search', 'index_exists', $index);
    }

    private static function ttlSeconds(): int
    {
        return (int) config('scout.index_exists_ttl_seconds', 3600);
    }
}
