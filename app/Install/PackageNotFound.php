<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use RuntimeException;

/**
 * Composer found no repository that offers a package: the application has not added the repository of a module
 * that is not on Packagist. It is not thrown when Composer could not reach a repository, because then the package may exist.
 */
final class PackageNotFound extends RuntimeException
{
    public function __construct(public readonly string $package, string $message)
    {
        parent::__construct($message);
    }
}
