<?php

declare(strict_types=1);

namespace Laraplate\Core\Logging;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes a query that took longer than `core.slow_query_log.threshold_ms` to the `slow_queries` log channel.
 *
 * The entry holds the connection, the duration, the SQL as the connection reports it (placeholders, never the
 * bindings), the number of bindings, a fingerprint of the query shape and the origin of the query: the route, or the
 * console command (a queue worker is named by its own command). The fingerprint is the same for the same query run
 * with other values or a longer `in` list, so repeated slow queries group in any log reader.
 *
 * It never throws: a failing channel is mentioned once per instance, by the class of its exception, and a query issued while an entry is being
 * written (a database log channel) is not logged.
 */
final class SlowQueryLogger
{
    private const float DEFAULT_THRESHOLD_MS = 500.0;

    private bool $writing = false;

    private bool $failureReported = false;

    public function handle(QueryExecuted $event): void
    {
        if ($this->writing || $event->time <= $this->threshold()) {
            return;
        }

        $this->writing = true;

        try {
            Log::channel('slow_queries')->warning('Slow query', [
                'connection' => $event->connectionName,
                'time_ms' => $event->time,
                'sql' => $event->sql,
                'fingerprint' => $this->fingerprint($event->sql),
                'binding_count' => count($event->bindings),
                'origin' => $this->origin(),
            ]);
        } catch (Throwable $exception) {
            $this->reportOnce($exception);
        } finally {
            $this->writing = false;
        }
    }

    private function threshold(): float
    {
        $threshold = config('core.slow_query_log.threshold_ms');

        return is_numeric($threshold) ? (float) $threshold : self::DEFAULT_THRESHOLD_MS;
    }

    /**
     * The shape of a query, as 16 hexadecimal characters: case folded, strings and numbers replaced by `?`, a list of
     * placeholders (`in (?, ?, ?)`, the rows of a multi-row insert) reduced to one, whitespace collapsed.
     */
    private function fingerprint(string $sql): string
    {
        $shape = mb_strtolower($sql);
        // Possessive quantifiers: a backtracking engine runs out of its JIT stack on a long literal or list, returns
        // null, and every long query would then share the hash of an empty string.
        $shape = $this->replace("/'(?:[^'\\\\]++|\\\\.|'')*+'/", '?', $shape);
        $shape = $this->replace('/\b\d+(?:\.\d+)?\b/', '?', $shape);
        $shape = $this->replace('/\(\s*+\?(?:\s*+,\s*+\?)*+\s*+\)(?:\s*+,\s*+\(\s*+\?(?:\s*+,\s*+\?)*+\s*+\))++/', '(?)', $shape);
        $shape = $this->replace('/\(\s*+\?(?:\s*+,\s*+\?)++\s*+\)/', '(?)', $shape);
        $shape = $this->replace('/\s++/', ' ', $shape);

        return mb_substr(hash('sha256', mb_trim($shape)), 0, 16);
    }

    /**
     * One normalising step. A step the regular expression engine cannot finish leaves the shape as it was, so the
     * fingerprint stays that of the query and never that of an empty string.
     */
    private function replace(string $pattern, string $replacement, string $shape): string
    {
        return preg_replace($pattern, $replacement, $shape) ?? $shape;
    }

    private function origin(): string
    {
        $route = request()->route();

        if ($route instanceof Route) {
            return $route->getName() ?? $route->uri();
        }

        return app()->runningInConsole() ? $this->consoleCommand() : 'unknown';
    }

    /**
     * The artisan command of this process: the first argument that is not an option. Another script's arguments are
     * never named, since they can be anything, a personal value included.
     */
    private function consoleCommand(): string
    {
        $arguments = $_SERVER['argv'] ?? [];
        $script = $arguments[0] ?? null;

        if (! is_string($script) || ! str_ends_with($script, 'artisan')) {
            return 'console';
        }

        foreach (array_slice($arguments, 1) as $argument) {
            if (is_string($argument) && ! str_starts_with($argument, '-')) {
                return $argument;
            }
        }

        return 'console';
    }

    /**
     * Says once per instance that the channel failed, by the class of the exception alone: the exception itself would
     * carry a trace, and the arguments of the frames above the query can hold the values it was run with.
     */
    private function reportOnce(Throwable $exception): void
    {
        if ($this->failureReported) {
            return;
        }

        $this->failureReported = true;

        try {
            Log::error('The slow_queries log channel failed', ['exception' => $exception::class]);
        } catch (Throwable) {
            // The log is a courtesy: nothing it does may break the request or the command that ran the query.
        }
    }
}
