<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;

return new class extends Migration
{
    public function up(): void
    {
        $table_name = CoreTables::Taggables->value;
        Schema::create($table_name, static function (Blueprint $table) use ($table_name): void {
            $table->foreignId('tag_id')->constrained(CoreTables::Tags->value, 'id', "{$table_name}_tag_id_FK")->cascadeOnDelete()->comment('The tag that the taggable belongs to');
            $table->morphs('taggable', "{$table_name}_morph_idx");

            // morphs() already indexes (taggable_type, taggable_id) for the inverse lookup; Oracle refuses a
            // second index on the same column list (ORA-01408).
            $table->primary(['tag_id', 'taggable_id', 'taggable_type'], "{$table_name}_primary_idx");

            // Records when a tag was attached to a taggable (see Pivot\Taggable).
            MigrateUtils::timestamps($table, hasCreateUpdate: true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(CoreTables::Taggables->value);
    }
};
