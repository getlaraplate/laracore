<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;

return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $cron_jobs_table = CoreTables::CronJobs->value;
        Schema::create($cron_jobs_table, function (Blueprint $table) use ($cron_jobs_table): void {
            $table->id();
            $table->string('name')->nullable(false)->comment('The name of the cron job');
            $table->string('command')->nullable(false)->comment('The command of the cron job');
            $table->json('parameters')->nullable(false)->comment('The parameters of the cron job');
            $table->string('schedule')->nullable(false)->comment('The schedule of the cron job');
            $table->boolean('is_active')->nullable(false)->index("{$cron_jobs_table}_is_active_IDX")->comment('Is the cron job active');
            $table->boolean('on_one_server')->nullable(false)->default(true)->comment('Run on a single server when several share the scheduler');
            $table->boolean('without_overlapping')->nullable(false)->default(true)->comment('Skip a run while the previous one is still running');
            $table->string('description')->nullable()->comment('The description of the cron job');

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: true,
                hasLocks: true,
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(CoreTables::CronJobs->value);
    }
};
