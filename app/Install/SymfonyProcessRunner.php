<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

use Closure;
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
     * @param  (Closure(string): void)|null  $onOutput
     * @param  array<string, string>  $environment
     */
    #[Override]
    public function run(array $command, string $cwd, ?Closure $onOutput = null, bool $tty = false, array $environment = []): ProcessResult
    {
        // Symfony keeps only the variables of the process that are also in $_SERVER once an environment is given, so
        // the whole environment, putenv() included, goes with it.
        $process = new Process($command, $cwd, $environment === [] ? null : [...getenv(), ...$environment], null, null);
        $process->setTty($tty);
        $process->run($onOutput instanceof Closure ? static fn (string $type, string $buffer) => $onOutput($buffer) : null);

        return new ProcessResult($process->getExitCode() ?? 1, $process->getOutput(), $process->getErrorOutput());
    }
}
