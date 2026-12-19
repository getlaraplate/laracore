<?php

declare(strict_types=1);

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Laraplate\Core\Database\StoredClassNameRewriter;
use Laraplate\Core\Enums\CoreTables;

/**
 * Rewrites the Laraplate class names stored in the Core tables and in the host tables Laravel owns, once the modules
 * have left their old root. Before that, and on a fresh database, it changes nothing.
 *
 * Serialized values (queued jobs, cache entries, sessions) are not rewritten: they load through the legacy alias.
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
            $rewriter->forward($connection, $table, $column);
        }

        foreach ($this->documentColumns() as [$table, $column]) {
            $rewriter->forwardJson($connection, $table, $column);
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
            $rewriter->backward($connection, $table, $column);
        }

        foreach ($this->documentColumns() as [$table, $column]) {
            $rewriter->backwardJson($connection, $table, $column);
        }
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
