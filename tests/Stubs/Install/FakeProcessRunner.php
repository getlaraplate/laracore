<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

use Closure;
use Laraplate\Core\Install\Contracts\ProcessRunner;
use Laraplate\Core\Install\ProcessResult;
use Override;

/**
 * Records each command, after handing it to `$beforeRun` when one is set, and answers it: with the standing answer
 * for one of its arguments when there is one, such as `route:list`, else with the next queued result, then with
 * success. A standing answer that is a list answers the calls in order, and its last result answers every later call.
 * Like the real runner, it hands the output callback both streams of the result: its output, then its error output.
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
     * The environment each call set on top of the inherited one, in call order.
     *
     * @var list<array<string, string>>
     */
    public array $environments = [];

    /**
     * Called with each command before it is answered, to look at or change what the child would see.
     *
     * @var (Closure(list<string>): void)|null
     */
    public ?Closure $beforeRun = null;

    /**
     * @param  list<ProcessResult>  $results
     * @param  array<string, ProcessResult|list<ProcessResult>>  $answers  The result of every command that has the key among its arguments.
     */
    public function __construct(private array $results = [], public array $answers = []) {}

    /**
     * The commands run so far that have the argument, in call order.
     *
     * @return list<list<string>>
     */
    public function commandsWith(string $argument): array
    {
        return array_values(array_filter(array_column($this->calls, 'command'), static fn (array $command): bool => in_array($argument, $command, true)));
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $environment
     */
    #[Override]
    public function run(array $command, string $cwd, ?Closure $onOutput = null, bool $tty = false, array $environment = []): ProcessResult
    {
        if ($this->beforeRun instanceof Closure) {
            ($this->beforeRun)($command);
        }

        $this->calls[] = ['command' => $command, 'cwd' => $cwd];
        $this->streaming[] = $onOutput instanceof Closure;
        $this->ttys[] = $tty;
        $this->environments[] = $environment;

        $key = array_keys(array_intersect_key($this->answers, array_flip($command)))[0] ?? null;
        $answer = $key === null ? null : $this->answers[$key];

        if (is_array($answer)) {
            $answer = count($answer) > 1 ? array_shift($this->answers[$key]) : ($answer[0] ?? null);
        }

        $result = $answer ?? array_shift($this->results) ?? new ProcessResult(0);

        if ($onOutput instanceof Closure) {
            foreach ([$result->output, $result->errorOutput] as $chunk) {
                if ($chunk !== '') {
                    $onOutput($chunk);
                }
            }
        }

        return $result;
    }
}
