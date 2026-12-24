<?php

declare(strict_types=1);

namespace Laraplate\Core\Overrides;

use Illuminate\Console\Command as BaseCommand;
use Laraplate\Core\Console\Concerns\HasBenchmark;
use Laraplate\Core\Exceptions\ModuleNotWritableException;
use Override;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

class Command extends BaseCommand
{
    use HasBenchmark;

    public function __construct()
    {
        parent::__construct();

        if (! $this->isRunningUnitTests() && $this->isLaunchedManually()) {
            $this->startBenchmark();
        }
    }

    public function __destruct()
    {
        if ($this->benchmarkStartTime !== null && ! $this->isRunningUnitTests() && app()->bound('config')) {
            $this->endBenchmark();
        }
    }

    /**
     * A command that refuses to write into a vendor module fails with the reason instead of a stack trace.
     */
    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::execute($input, $output);
        } catch (Throwable $exception) {
            // The guard throws from inside handle(), which the parent's execute() declares nothing about.
            if (! $exception instanceof ModuleNotWritableException) {
                throw $exception;
            }

            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    private function isRunningUnitTests(): bool
    {
        if (! function_exists('app')) {
            return false;
        }

        try {
            return app()->runningUnitTests();
        } catch (Throwable) {
            return false;
        }
    }

    private function isRunningInConsole(): bool
    {
        return app()->runningInConsole();
    }

    private function isLaunchedManually(): bool
    {
        if (! $this->isRunningInConsole()) {
            return false;
        }

        $interactive = $this->input?->isInteractive() ?? false;

        $has_tty = false;

        if (function_exists('posix_isatty') && defined('STDIN')) {
            $has_tty = posix_isatty(STDIN);
        }

        return $interactive || $has_tty;
    }
}
