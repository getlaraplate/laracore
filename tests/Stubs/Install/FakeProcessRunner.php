<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Closure;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\ProcessResult;
use Override;

/**
 * Records each command and answers with the queued results, then with success.
 */
final class FakeProcessRunner implements ProcessRunner
{
    /**
     * @var list<array{command: list<string>, cwd: string}>
     */
    public array $calls = [];

    /**
     * Whether each call came with an output callback, in call order.
     *
     * @var list<bool>
     */
    public array $streaming = [];

    /**
     * Whether each call asked for the terminal, in call order.
     *
     * @var list<bool>
     */
    public array $ttys = [];

    /**
     * @param  list<ProcessResult>  $results
     */
    public function __construct(private array $results = []) {}

    /**
     * @param  list<string>  $command
     */
    #[Override]
    public function run(array $command, string $cwd, ?Closure $onOutput = null, bool $tty = false): ProcessResult
    {
        $this->calls[] = ['command' => $command, 'cwd' => $cwd];
        $this->streaming[] = $onOutput instanceof Closure;
        $this->ttys[] = $tty;

        $result = array_shift($this->results) ?? new ProcessResult(0);

        if ($onOutput instanceof Closure && $result->output !== '') {
            $onOutput($result->output);
        }

        return $result;
    }
}
