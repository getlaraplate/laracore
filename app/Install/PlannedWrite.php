<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

/**
 * A file the install command plans to write: its path relative to the application, the diff it shows, and the
 * content it writes, so that what is written is exactly what was shown.
 */
final readonly class PlannedWrite
{
    public function __construct(
        public string $path,
        public string $diff,
        public string $content,
    ) {}
}
