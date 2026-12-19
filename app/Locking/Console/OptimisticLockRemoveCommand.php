<?php

declare(strict_types=1);

namespace Laraplate\Core\Locking\Console;

use Laraplate\Core\Cache\Labels\CacheLabelInvalidator;
use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Services\PerModelSettingResolver;
use Override;

final class OptimisticLockRemoveCommand extends OptimisticLockAddCommand
{
    #[Override]
    public $signature = 'model:optimistic-lock-remove {model} {--namespace=}';

    #[Override]
    public $description = 'Add a migration to remove optimistic locking columns to a model <fg=green>(⚡ Laraplate\Core)</fg=green>';

    #[Override]
    protected string $operation = 'remove';

    #[Override]
    protected function updateSettingsTable(string $table, bool $enabled): void
    {
        $key_name = PerModelSettingResolver::nameFor(CoreDatabaseSeeder::OPTIMISTIC_LOCK_NAME_PREFIX, $table);

        $setting = new Setting;
        $setting->newQuery()->where('name', $key_name)->forceDelete();

        // A mass delete fires no model event: flush the settings table after its commit.
        app(CacheLabelInvalidator::class)->flushTable($setting->getTable(), $setting);
    }
}
