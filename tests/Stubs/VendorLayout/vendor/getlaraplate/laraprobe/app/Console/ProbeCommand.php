<?php

declare(strict_types=1);

namespace Laraplate\Probe\Console;

use Illuminate\Console\Command;

/**
 * A console command of the vendor-layout fixture module.
 */
final class ProbeCommand extends Command
{
    protected $signature = 'probe:ping';

    protected $description = 'Answers from the vendor-layout fixture module';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
