<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `source_updated_at` is DATETIME, not TIMESTAMP: the registry writes the source instant as a UTC wall-clock
     * string, and MySQL and MariaDB read a TIMESTAMP string in the session time zone, so a UTC instant that falls in
     * a local DST gap (for example 2025-03-30 02:45:37 in Europe/Rome) is rejected with error 1292.
     */
    public function up(): void
    {
        $table_name = CoreTables::RecordOrigins->value;
        Schema::create($table_name, static function (Blueprint $table) use ($table_name): void {
            $table->id();
            $table->morphs('referable');
            $table->string('source_key')->comment('Machine key of the origin source, e.g. naxos_api');
            $table->string('source_label')->nullable()->comment('Human-readable name of the origin source');
            $table->string('external_id')->nullable()->comment('Identifier of the record in the origin source, null for manual origins');
            $table->char('fingerprint', 64)->nullable();
            $table->string('url', 2048)->nullable()->comment('Link to the record in the origin source');
            $table->dateTime('source_updated_at')->nullable();

            MigrateUtils::timestamps($table, hasCreateUpdate: true);

            $table->unique(['referable_type', 'source_key', 'external_id'], "{$table_name}_identity_UN");
            $table->index(['source_key', 'source_updated_at'], "{$table_name}_source_updated_IDX");
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(CoreTables::RecordOrigins->value);
    }
};
