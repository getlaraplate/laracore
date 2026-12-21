<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Laraplate\Core\Install\Contracts\ProcessRunner;
use Override;
use Symfony\Component\Process\Process;

/**
 * Runs child processes with Symfony Process, without a time limit: a `composer require` can be slow.
 */
final readonly class SymfonyProcessRunner implements ProcessRunner
{
    /**
     * @param  list<string>  $command
     */
    #[Override]
    public function run(array $command, string $cwd): ProcessResult
    {
        $process = new Process($command, $cwd, null, null, null);
        $process->run();

        return new ProcessResult($process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput());
    }
}
