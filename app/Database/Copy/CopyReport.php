<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Copy;

/**
 * The outcome of a copy: row counts on both sides for every table that was attempted.
 */
final readonly class CopyReport
{
    /**
     * @param  array<string, array{source: int, target: int, error: string|null}>  $tables
     * @param  list<string>  $missing  Source tables that do not exist on the target.
     * @param  list<string>  $constraint_errors  Constraints that could not be put back after the load.
     */
    public function __construct(
        public array $tables,
        public array $missing = [],
        public array $constraint_errors = [],
    ) {}

    public function isSuccessful(): bool
    {
        if ($this->constraint_errors !== []) {
            return false;
        }

        foreach ($this->tables as $table) {
            if ($table['error'] !== null || $table['source'] !== $table['target']) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string> The tables whose counts differ or that failed.
     */
    public function failedTables(): array
    {
        $failed = [];

        foreach ($this->tables as $name => $table) {
            if ($table['error'] !== null || $table['source'] !== $table['target']) {
                $failed[] = $name;
            }
        }

        return $failed;
    }
}
