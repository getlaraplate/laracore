<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Enums\CoreTables;
use Modules\Core\Models\Media;

return new class extends Migration
{
    public function up(): void
    {
        $table_name = CoreTables::Media->value;

        if (! Schema::hasColumn($table_name, 'content_hash')) {
            Schema::table($table_name, static function (Blueprint $table): void {
                $table->string('content_hash')->nullable()->comment('File content hash, mirrored from custom_properties for indexed lookups');
            });
        }

        if (! Schema::hasIndex($table_name, $this->indexName())) {
            Schema::table($table_name, function (Blueprint $table): void {
                $table->index('content_hash', $this->indexName());
            });
        }

        $this->backfill();
    }

    public function down(): void
    {
        $table_name = CoreTables::Media->value;

        if (Schema::hasIndex($table_name, $this->indexName())) {
            Schema::table($table_name, function (Blueprint $table): void {
                $table->dropIndex($this->indexName());
            });
        }

        if (Schema::hasColumn($table_name, 'content_hash')) {
            Schema::table($table_name, static function (Blueprint $table): void {
                $table->dropColumn('content_hash');
            });
        }
    }

    /**
     * Reads the JSON in PHP so it stays portable across every supported driver.
     */
    private function backfill(): void
    {
        $table_name = CoreTables::Media->value;
        $query = (new Media())->newQuery()->withoutGlobalScopes()->toBase();

        $query->from($table_name)
            ->whereNull('content_hash')
            ->select(['id', 'custom_properties'])
            ->chunkById(500, static function ($rows) use ($table_name, $query): void {
                foreach ($rows as $row) {
                    $custom = is_string($row->custom_properties)
                        ? json_decode($row->custom_properties, true)
                        : $row->custom_properties;
                    $hash = is_array($custom) ? ($custom['content_hash'] ?? null) : null;

                    if (! is_string($hash) || $hash === '') {
                        continue;
                    }

                    $query->newQuery()->from($table_name)->where('id', $row->id)->update(['content_hash' => $hash]);
                }
            });
    }

    private function indexName(): string
    {
        return CoreTables::Media->value . '_content_hash_idx';
    }
};
