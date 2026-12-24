<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

/**
 * The outcome of a child process.
 */
final readonly class ProcessResult
{
    public function __construct(
        public int $exitCode,
        public string $output = '',
        public string $errorOutput = '',
    ) {}

    /**
     * Whether the process ended with exit code zero.
     */
    public function successful(): bool
    {
        return $this->exitCode === 0;
    }
}
