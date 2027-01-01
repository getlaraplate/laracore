<?php

declare(strict_types=1);

namespace Laraplate\Core\Authorization;

/**
 * Process-scoped registry of model classes whose per-row `retrieved` select check
 * (see {@see \Laraplate\Core\Models\Concerns\HasValidations}) is temporarily suppressed.
 *
 * The CRUD read engine already ensures the table-level `select` permission once and
 * applies row-level ACL filters before hydrating, so re-running the identical
 * table-level check for every hydrated row is pure overhead on a list. Suppression is
 * scoped to a single class and a single call (push/pop around the query execution), so
 * eager-loaded relations and every read outside such a context stay fully guarded.
 *
 * {@see self::forSystemRead()} suppresses the check for every class, for reads the
 * application takes on its own behalf and never hands to the acting user.
 * {@see self::forSearchedRows()} is the same for the rows a search engine reads to answer with keys, and
 * keeps the check on the searched class.
 */
final class RetrievedSelectGuard
{
    /**
     * @var array<class-string, int>
     */
    private static array $suppressed = [];

    private static int $systemReads = 0;

    /**
     * The searched classes of the running {@see self::forSearchedRows()} calls, innermost last.
     *
     * @var list<class-string>
     */
    private static array $searched = [];

    /**
     * Run a callback with the per-row select check suppressed for the given class.
     *
     * @template TReturn
     *
     * @param  class-string  $modelClass
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function without(string $modelClass, callable $callback): mixed
    {
        self::$suppressed[$modelClass] = (self::$suppressed[$modelClass] ?? 0) + 1;

        try {
            return $callback();
        } finally {
            if (--self::$suppressed[$modelClass] <= 0) {
                unset(self::$suppressed[$modelClass]);
            }
        }
    }

    /**
     * Run a callback with the per-row select check suppressed for every class.
     *
     * For a read the application takes on its own behalf, whose rows never reach the acting
     * user: re-indexing a content in the search engine after one of its parts changed, for
     * instance, reads the content and every relation of its search document whatever the
     * caller who changed the part may read. Search results are filtered again when they are
     * served. Only the select check is lifted: writes inside the callback stay guarded.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function forSystemRead(callable $callback): mixed
    {
        self::$systemReads++;

        try {
            return $callback();
        } finally {
            self::$systemReads--;
        }
    }

    /**
     * Run a search with the per-row select check suppressed for every class but the searched one.
     *
     * An engine answers with keys, and takes them from models it hydrates: Scout reads the hits back from the
     * database, and the collection engine builds the search document of every candidate. Those models load the
     * relations they load on their own (the preset and the entity of a content) and the ones their document reads,
     * whatever the caller may read of them. The callback must return keys, scores and totals only: the records the
     * caller gets are read again, under their own permissions. The searched class keeps its check, so nobody searches
     * an entity they may not select.
     *
     * What the engine matches is the whole search document, so a hit can tell a caller that a related name they may not
     * read is in it: a content is found by the name of its contributor. The names themselves are never in the answer.
     *
     * @template TReturn
     *
     * @param  class-string  $modelClass
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function forSearchedRows(string $modelClass, callable $callback): mixed
    {
        self::$searched[] = $modelClass;

        try {
            return $callback();
        } finally {
            array_pop(self::$searched);
        }
    }

    /**
     * @param  class-string  $modelClass
     */
    public static function isSuppressed(string $modelClass): bool
    {
        return self::$systemReads > 0
            || isset(self::$suppressed[$modelClass])
            || (self::$searched !== [] && ! in_array($modelClass, self::$searched, true));
    }
}
