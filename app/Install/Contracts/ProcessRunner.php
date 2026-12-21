<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Contracts;

use Laraplate\Core\Install\ProcessResult;

/**
 * Runs a child process. Every `composer` and `php artisan` call of the install command goes through it.
 */
interface ProcessRunner
{
    /**
     * Run the command in the directory and wait for it to end.
     *
     * @param  list<string>  $command
     */
    public function run(array $command, string $cwd): ProcessResult;
}
