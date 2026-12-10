<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Enums\CoreTables;

return new class extends Migration
{
    public function up(): void
    {
        $table_name = CoreTables::ModelEmbeddings->value;

        if (Schema::hasIndex($table_name, $this->indexName())) {
            return;
        }

        Schema::table($table_name, function (Blueprint $table): void {
            $table->index('model_key', $this->indexName());
        });
    }

    public function down(): void
    {
        $table_name = CoreTables::ModelEmbeddings->value;

        if (! Schema::hasIndex($table_name, $this->indexName())) {
            return;
        }

        Schema::table($table_name, function (Blueprint $table): void {
            $table->dropIndex($this->indexName());
        });
    }

    private function indexName(): string
    {
        return CoreTables::ModelEmbeddings->value . '_model_key_idx';
    }
};
