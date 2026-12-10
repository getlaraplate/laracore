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
        foreach ($this->indexes() as $name => $definition) {
            if (Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($definition, $name): void {
                $table->index($definition['columns'], $name);
            });
        }
    }

    public function down(): void
    {
        foreach ($this->indexes() as $name => $definition) {
            if (! Schema::hasIndex($definition['table'], $name)) {
                continue;
            }

            Schema::table($definition['table'], static function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    /**
     * @return array<string, array{table: string, columns: list<string>}> index name => definition
     */
    private function indexes(): array
    {
        return [
            'core_versions_sets_root_table_ref_idx' => [
                'table' => CoreTables::VersionSets->value,
                'columns' => ['root_table_ref'],
            ],
            'core_versions_change_type_relation_path_idx' => [
                'table' => CoreTables::Versions->value,
                'columns' => ['change_type', 'relation_path'],
            ],
            'core_versions_created_at_id_idx' => [
                'table' => CoreTables::Versions->value,
                'columns' => ['created_at', 'id'],
            ],
        ];
    }
};
