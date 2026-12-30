<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Helpers\MigrateUtils;

return new class() extends Migration
{
    public function up(): void
    {
        $table_name = CoreTables::PrivacyExports->value;

        Schema::create($table_name, function (Blueprint $table) use ($table_name): void {
            $table->id();
            $table->string('subject_alias', 64)->nullable(false)->comment('The kind of subject exported, as registered: user, crm_contact');
            $table->string('subject_id', 64)->nullable(false)->comment('The key of the subject; never a personal value');
            $table->unsignedBigInteger('exported_by')->nullable(true)->comment('The user who ran the export');

            $table->index(['subject_alias', 'subject_id'], "{$table_name}_subject_IDX");
            $table->foreign('exported_by', "{$table_name}_exported_by_FK")->references('id')->on(CoreTables::Users->value)->nullOnDelete();

            MigrateUtils::timestamps($table, hasCreateUpdate: true, hasSoftDelete: false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(CoreTables::PrivacyExports->value);
    }
};
