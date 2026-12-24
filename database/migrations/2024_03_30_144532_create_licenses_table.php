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
     */
    public function up(): void
    {
        Schema::create(CoreTables::Licenses->value, function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique()->comment('Public license reference shown to customers');
            $table->boolean('is_deleted')->default(false)->comment('Soft delete flag (see SoftDeletes trait scope)');

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: false,
                hasLocks: false,
                hasValidity: true,
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(CoreTables::Licenses->value);
    }
};
