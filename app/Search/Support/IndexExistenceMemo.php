<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Support;

use Illuminate\Support\Facades\Cache;
use Laraplate\Core\Cache\CacheManager;
use Throwable;

/**
 * Remembers which search indexes are known to exist, so a save does not pay an engine round trip.
 *
 * The answer lives in a static array (per process) backed by a shared cache entry with a TTL
 * (`scout.index_exists_ttl_seconds`). Whoever creates or deletes an index calls `forget()` for
 * that name, which drops the static entry and the shared cache entry, so other processes stop
 * trusting it. `flush()` only clears this process's static array (run before every queued job,
 * so a worker re-reads the shared cache). A cache outage degrades to "unknown".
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

        try {
            if (Cache::get(self::cacheKey($index)) === true) {
                self::$known[$index] = true;

                return true;
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    public static function remember(string $index): void
    {
        self::$known[$index] = true;

        try {
            Cache::put(self::cacheKey($index), true, self::ttlSeconds());
        } catch (Throwable) {
            // Static-only memo: a cache outage must not break a save.
        }
    }

    /**
     * Drop one index from this process and from the shared cache.
     */
    public static function forget(string $index): void
    {
        unset(self::$known[$index]);

        try {
            Cache::forget(self::cacheKey($index));
        } catch (Throwable) {
            // Nothing shared to drop while the cache is down.
        }
    }

    /**
     * Clear this process's static memo only; the shared cache entries stay.
     */
    public static function flush(): void
    {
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
