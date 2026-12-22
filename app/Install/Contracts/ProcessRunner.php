<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Contracts;

use Closure;
use Laraplate\Core\Install\ProcessResult;

/**
 * Runs a child process. Every `composer` and `php artisan` call of the install command goes through it.
 */
interface ProcessRunner
{
    /**
     * Run the command in the directory and wait for it to end. Each chunk the child writes, to either stream,
     * is handed to `$onOutput` as it arrives, so a slow command shows progress; the result still holds it all.
     * With `$tty` the child gets the terminal, so its prompts reach the user; its output then bypasses `$onOutput`.
     * The child inherits the environment, with `$environment` set on top of it.
     *
     * @param  list<string>  $command
     * @param  (Closure(string): void)|null  $onOutput
     * @param  array<string, string>  $environment
     */
    public function run(array $command, string $cwd, ?Closure $onOutput = null, bool $tty = false, array $environment = []): ProcessResult;
}
