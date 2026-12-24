<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Copy;

/**
 * What one `db:copy` run is asked to do.
 */
final readonly class CopyOptions
{
    /**
     * @param  list<string>  $only  Tables to copy; empty means every table.
     * @param  list<string>  $except  Tables never to copy, on top of the configured skip list.
     * @param  array<string, string>  $overrides  Keys of the target connection configuration to replace, e.g. `host`.
     */
    public function __construct(
        public array $only = [],
        public array $except = [],
        public int $chunk = 1000,
        public bool $migrate = true,
        public bool $force = false,
        public array $overrides = [],
    ) {}
}
