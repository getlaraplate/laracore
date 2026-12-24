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
        $fields_table = CoreTables::Fields->value;
        Schema::create($fields_table, static function (Blueprint $table) use ($fields_table): void {
            $table->id();
            $table->string('name')->nullable(false)->comment('The name of the field');
            $table->string('type')->nullable(false)->comment('The type of the field');
            $table->json('options')->nullable(false)->comment('The options of the field');
            $table->boolean('is_slug')->default(false)->nullable(false)->comment('Whether the field takes part in the slug');
            $table->boolean('is_active')->default(true)->nullable(false)->index("{$fields_table}_is_active_IDX")->comment('Whether the field is active');
            $table->boolean('is_translatable')->default(false)->nullable(false)->comment('Whether the field is translatable');

            MigrateUtils::timestamps(
                $table,
                hasCreateUpdate: true,
                hasSoftDelete: true,
            );

            $table->unique(['name', 'deleted_at'], "{$fields_table}_name_UN");
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists(CoreTables::Fields->value);
    }
};
