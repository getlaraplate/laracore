<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install;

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
     * @param  list<ProcessResult>  $results
     */
    public function __construct(private array $results = []) {}

    /**
     * @param  list<string>  $command
     */
    #[Override]
    public function run(array $command, string $cwd): ProcessResult
    {
        $this->calls[] = ['command' => $command, 'cwd' => $cwd];

        return array_shift($this->results) ?? new ProcessResult(0);
    }
}
