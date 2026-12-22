<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Steps\Concerns;

use Laraplate\Core\Install\InstallConsole;
use Laraplate\Core\Install\PlannedWrite;
use RuntimeException;

/**
 * Writes what a step planned, exactly as planned. A change to an existing file is shown first and written only
 * after a yes; when the run is not interactive it is shown with what to do instead, and not written.
 *
 * @property-read InstallConsole $console
 * @property-read string $basePath
 */
trait WritesPlannedFiles
{
    /**
     * Write a planned file and say so.
     *
     * @throws RuntimeException when the file cannot be written
     */
    private function writePlanned(PlannedWrite $write, string $done): void
    {
        $file = str_starts_with($write->path, '/') ? $write->path : $this->basePath . '/' . $write->path;

        if (! is_dir(dirname($file)) && ! mkdir(dirname($file), 0o755, true) && ! is_dir(dirname($file))) {
            throw new RuntimeException(sprintf('Could not create the directory of %s.', $write->path));
        }

        if (file_put_contents($file, $write->content) === false) {
            throw new RuntimeException(sprintf('Could not write %s.', $write->path));
        }

        $this->console->info(sprintf('%s %s', $done, $write->path));
    }

    /**
     * Show the diff of a change to an existing file, ask, and write it after a yes. Returns whether it was written.
     *
     * @throws RuntimeException when the file cannot be written
     */
    private function changeAfterYes(PlannedWrite $write, string $instead): bool
    {
        $this->console->lines(explode("\n", mb_rtrim($write->diff, "\n")));

        if (! $this->console->interactive()) {
            $this->console->warn(sprintf('%s was not changed: the run is not interactive. %s', $write->path, $instead));

            return false;
        }

        if (! $this->console->confirm(sprintf('Apply this change to %s?', $write->path), true)) {
            $this->console->warn(sprintf('%s was not changed. %s', $write->path, $instead));

            return false;
        }

        $this->writePlanned($write, 'Changed');

        return true;
    }

    /**
     * A path relative to the application when it lies inside it, else the absolute path.
     */
    private function relative(string $path): string
    {
        return str_starts_with($path, $this->basePath . '/') ? mb_substr($path, mb_strlen($this->basePath) + 1) : $path;
    }
}
