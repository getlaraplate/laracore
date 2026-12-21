<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Database\StoredClassNameRewriter;
use Laraplate\Core\Database\StoredDocumentsRewrite;
use Laraplate\Core\Enums\CoreTables;

/**
 * Rewrites the Laraplate class names stored in the Core tables and in the host tables Laravel owns, once the modules
 * have left their old root. Before that, and on a fresh database, it changes nothing.
 *
 * Serialized values (queued jobs, cache entries, sessions) are not rewritten here: Core's queue handler rewrites a
 * queued command when a worker takes it, and the rest load through the legacy alias. A JSON document with a serialized
 * part is left whole; the number of such documents is logged as a warning per column, on the way up and back.
 */
return new class() extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        /** @var ConnectionInterface $connection */
        $connection = app('db')->connection();
        $rewriter = app(StoredClassNameRewriter::class);

        foreach ($this->classNameColumns() as [$table, $column]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $rewriter->forward($connection, $table, $column);
        }

        foreach ($this->documentColumns() as [$table, $column]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $this->warnAboutSkippedDocuments($table, $column, $rewriter->forwardJson($connection, $table, $column));
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        /** @var ConnectionInterface $connection */
        $connection = app('db')->connection();
        $rewriter = app(StoredClassNameRewriter::class);

        foreach ($this->classNameColumns() as [$table, $column]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $rewriter->backward($connection, $table, $column);
        }

        foreach ($this->documentColumns() as [$table, $column]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $this->warnAboutSkippedDocuments($table, $column, $rewriter->backwardJson($connection, $table, $column));
        }
    }

    /**
     * Logs a warning naming the column when the rewrite left documents whole because a part of them looks serialized.
     */
    private function warnAboutSkippedDocuments(string $table, string $column, StoredDocumentsRewrite $rewrite): void
    {
        if ($rewrite->skippedSerialized === 0) {
            return;
        }

        Log::warning('Stored class names left unchanged in JSON documents that hold PHP-serialized data.', [
            'table' => $table,
            'column' => $column,
            'documents' => $rewrite->skippedSerialized,
        ]);
    }

    /**
     * The string columns holding a class name: morph types, seeder classes and notification classes.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function classNameColumns(): array
    {
        return [
            [CoreTables::ModelEmbeddings->value, 'model_type'],
            [CoreTables::RecordOrigins->value, 'referable_type'],
            [CoreTables::OutboxEvents->value, 'aggregate_type'],
            [CoreTables::Modifications->value, 'modifiable_type'],
            [CoreTables::Modifications->value, 'modifier_type'],
            [CoreTables::Approvals->value, 'approver_type'],
            [CoreTables::Disapprovals->value, 'disapprover_type'],
            [CoreTables::VersionSets->value, 'root_type'],
            [CoreTables::VersionsEpochs->value, 'root_type'],
            [CoreTables::Versions->value, 'versionable_type'],
            [CoreTables::SeedRuns->value, 'node'],
            [CoreTables::Media->value, 'model_type'],
            [CoreTables::ModelHasRoles->value, 'model_type'],
            [CoreTables::ModelHasPermissions->value, 'model_type'],
            ['notifications', 'notifiable_type'],
            ['notifications', 'type'],
            ['personal_access_tokens', 'tokenable_type'],
        ];
    }

    /**
     * The JSON columns whose documents hold class names: the morph types of the ACL filters and the model attributes
     * kept by the versions.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function documentColumns(): array
    {
        return [
            [CoreTables::Acls->value, 'filters'],
            [CoreTables::Versions->value, 'contents'],
            [CoreTables::Versions->value, 'original_contents'],
        ];
    }
};
