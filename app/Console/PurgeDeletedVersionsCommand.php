<?php

declare(strict_types=1);

namespace Laraplate\Core\Console;

use function config;

use Illuminate\Database\Eloquent\Collection;
use Laraplate\Core\Models\VersionSet;
use Laraplate\Core\Overrides\Command;
use Laraplate\Core\Versioning\HardDeleteSnapshots;
use Override;

/**
 * Removes the snapshots of the records deleted for good once `hard_deletes.expiration_days` have passed (D35): after
 * that the records can no longer be recovered. The rows of each set, per locale, link and origin, go by cascade. The
 * versioning setting of the table is not read: a snapshot expires whatever the table's history does now.
 */
final class PurgeDeletedVersionsCommand extends Command
{
    public const int CHUNK = 500;

    /**
     * The name and signature of the console command.
     */
    #[Override]
    protected $signature = 'versions:purge-deleted';

    /**
     * The console command description.
     */
    #[Override]
    protected $description = 'Purge the expired snapshots of records deleted for good <fg=green>(⚡ Laraplate\Core)</fg=green>';

    public function handle(HardDeleteSnapshots $snapshots): void
    {
        $days = config('core.hard_deletes.expiration_days');

        if (! is_numeric($days) || (int) $days <= 0) {
            $this->info('Snapshots never expire (hard_deletes.expiration_days is 0).');

            return;
        }

        $removed = 0;
        $set = new VersionSet;

        $snapshots->expiredBefore(now()->subDays((int) $days))->select($set->getQualifiedKeyName())->chunkById(
            self::CHUNK,
            static function (Collection $sets) use (&$removed): void {
                $removed += VersionSet::query()->whereKey($sets->modelKeys())->delete();
            },
            $set->getQualifiedKeyName(),
            $set->getKeyName(),
        );

        $this->info(sprintf('Purged %d expired snapshot(s).', $removed));
    }
}
