<?php

declare(strict_types=1);

use Laraplate\Core\Database\Seeders\CoreDatabaseSeeder;
use Laraplate\Core\Models\CronJob;
use Laraplate\Core\Models\Setting;

/*
 * The seeder gives the snapshots of deleted records 30 days (D35) and schedules the expiry through two cron rows,
 * created once: an administrator's edit of either survives a reseed.
 */

it('seeds the expiry setting and the two cron rows once, keeping an administrator\'s edits', function (): void {
    $this->artisan('db:seed', ['--class' => CoreDatabaseSeeder::class])->assertSuccessful();

    $setting = Setting::query()->withoutGlobalScopes()->where('name', 'hard_deletes.expiration_days')->sole();
    $crons = CronJob::query()->withoutGlobalScopes()->whereIn('name', ['clearExpiredModels', 'purgeDeletedVersions'])->get()->keyBy('name');

    expect($setting->value)->toBe(30)
        ->and($setting->group_name)->toBe('hard_deletes')
        ->and($crons['clearExpiredModels']->command)->toBe('model:clear-expired')
        ->and($crons['purgeDeletedVersions']->command)->toBe('versions:purge-deleted')
        ->and((bool) $crons['clearExpiredModels']->is_active)->toBeTrue()
        ->and((bool) $crons['purgeDeletedVersions']->is_active)->toBeTrue();

    CronJob::query()->withoutGlobalScopes()->where('name', 'purgeDeletedVersions')->toBase()->update(['schedule' => '15 4 * * *', 'is_active' => false]);

    $this->artisan('db:seed', ['--class' => CoreDatabaseSeeder::class])->assertSuccessful();

    $kept = CronJob::query()->withoutGlobalScopes()->where('name', 'purgeDeletedVersions')->sole();

    expect(CronJob::query()->withoutGlobalScopes()->where('name', 'purgeDeletedVersions')->count())->toBe(1)
        ->and($kept->getRawOriginal('schedule'))->toBe('15 4 * * *')
        ->and((bool) $kept->is_active)->toBeFalse();
});
