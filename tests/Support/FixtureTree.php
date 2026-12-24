<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A fingerprint of a directory tree: its directories, its files, their paths and their contents.
 *
 * Two fingerprints differ when a file was added, removed or changed (an empty directory included) between them.
 */
final class FixtureTree
{
    /**
     * @return array<string, string> the sha1 of each file and `directory` for each directory, by path relative to the directory
     */
    public static function fingerprint(string $directory): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            $relative = mb_substr($file->getPathname(), mb_strlen($directory));
            $files[$relative] = $file->isFile() ? (string) sha1_file($file->getPathname()) : 'directory';
        }

        ksort($files);

        return $files;
    }
}
