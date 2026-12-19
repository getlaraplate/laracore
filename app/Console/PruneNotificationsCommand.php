<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use function config;

use Illuminate\Notifications\DatabaseNotification;
use Laraplate\Core\Overrides\Command;
use Override;

/**
 * Delete the database notifications read longer ago than the retention window, in chunks by id so that
 * no single statement locks or scans the whole table. Unread notifications are never deleted.
 */
final class PruneNotificationsCommand extends Command
{
    private const int CHUNK_SIZE = 1000;

    /**
     * The name and signature of the console command.
     */
    #[Override]
    protected $signature = 'notifications:prune';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Prune read notifications older than the retention window <fg=green>(⚡ Laraplate\Core)</fg=green>';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $value = config('core.notifications.retention_days', 90);
        $retention_days = is_numeric($value) ? (int) $value : 90;

        if ($retention_days <= 0) {
            return self::SUCCESS;
        }

        $cutoff = now()->subDays($retention_days);
        $deleted_count = 0;

        do {
            /** @var list<string> $ids */
            $ids = DatabaseNotification::query()
                ->whereNotNull('read_at')
                ->where('read_at', '<', $cutoff)
                ->limit(self::CHUNK_SIZE)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            $deleted_count += DatabaseNotification::query()->whereIn('id', $ids)->delete();
        } while (count($ids) === self::CHUNK_SIZE);

        $this->info("Pruned {$deleted_count} read notification(s).");

        return self::SUCCESS;
    }
}
