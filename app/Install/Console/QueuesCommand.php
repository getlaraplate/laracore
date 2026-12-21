<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Console;

use Illuminate\Console\Command;
use Override;

/**
 * Print the queues Horizon supervises as one comma-separated line, for `queue:listen --queue=`.
 */
final class QueuesCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    #[Override]
    protected $signature = 'laraplate:queues';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Print the supervised queue names as a comma-separated line <fg=green>(⚡ Laraplate\Core)</fg=green>';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $supervisors = config('horizon.defaults');
        $queues = [];

        if (is_array($supervisors)) {
            foreach ($supervisors as $supervisor) {
                if (! is_array($supervisor)) {
                    continue;
                }

                foreach ((array) ($supervisor['queue'] ?? []) as $queue) {
                    if (is_string($queue) && $queue !== '') {
                        $queues[] = $queue;
                    }
                }
            }
        }

        $this->line(implode(',', array_values(array_unique($queues))));

        return self::SUCCESS;
    }
}
