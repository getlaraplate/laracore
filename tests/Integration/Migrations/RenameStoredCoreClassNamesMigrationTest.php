<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laraplate\Core\Tests\Stubs\Database\StoredClassNamesFixture;

uses()->group('engines');

/*
 * Core's data migration rewrites the Laraplate class names stored in the Core tables and in the host tables Laravel
 * owns: morph types, the seeder classes of the seed runs, notification classes, and the class names inside the ACL
 * filters and the version contents. Application values stay as they are, a second run changes nothing, and down()
 * puts the old names back.
 */

const CORE_STORED_CLASS_NAMES_MIGRATION = 'Modules/Core/database/migrations/2026_12_19_100000_rename_stored_core_class_names.php';

/**
 * @return array<string, list<string>>
 */
function core_stored_class_name_columns(): array
{
    return [
        'core_model_embeddings' => ['model_type'],
        'core_record_origins' => ['referable_type'],
        'core_outbox_events' => ['aggregate_type'],
        'core_modifications' => ['modifiable_type', 'modifier_type'],
        'core_approvals' => ['approver_type'],
        'core_disapprovals' => ['disapprover_type'],
        'core_versions_sets' => ['root_type'],
        'core_versions_epochs' => ['root_type'],
        'core_versions' => ['versionable_type'],
        'core_seed_runs' => ['node'],
        'vend_media' => ['model_type'],
        'vend_model_has_roles' => ['model_type'],
        'vend_model_has_permissions' => ['model_type'],
        'notifications' => ['notifiable_type', 'type'],
        'personal_access_tokens' => ['tokenable_type'],
    ];
}

/**
 * @return array<string, list<string>>
 */
function core_stored_class_name_json_columns(): array
{
    return [
        'core_acls' => ['filters'],
        'core_versions' => ['contents', 'original_contents'],
    ];
}

/**
 * @return list<string>
 */
function core_stored_class_name_values(): array
{
    return ['Modules\\Core\\Models\\User', ...StoredClassNamesFixture::FOREIGN_VALUES];
}

/**
 * @return list<string>
 */
function core_stored_class_name_documents(): array
{
    return array_map(
        static fn (string $value): string => (string) json_encode(['filters' => [['relation' => 'model', 'morph_types' => [$value]]]]),
        core_stored_class_name_values(),
    );
}

/**
 * Every column and document of the scratch database, keyed `table.column`.
 *
 * @return array<string, list<string>>
 */
function core_stored_class_names_snapshot(StoredClassNamesFixture $fixture): array
{
    $snapshot = [];

    foreach ([core_stored_class_name_columns(), core_stored_class_name_json_columns()] as $columns) {
        foreach ($columns as $table => $names) {
            foreach ($names as $column) {
                $snapshot["{$table}.{$column}"] = $fixture->values($table, $column);
            }
        }
    }

    return $snapshot;
}

function core_stored_class_names_migration(): Migration
{
    return require base_path(CORE_STORED_CLASS_NAMES_MIGRATION);
}

beforeEach(function (): void {
    StoredClassNamesFixture::bindNamespace();
});

it('names columns the schema has', function (): void {
    foreach ([core_stored_class_name_columns(), core_stored_class_name_json_columns()] as $columns) {
        foreach ($columns as $table => $names) {
            foreach ($names as $column) {
                expect(Schema::hasColumn($table, $column))->toBeTrue("{$table}.{$column}");
            }
        }
    }
});

it('rewrites the stored Laraplate class names, is idempotent and goes back', function (): void {
    $fixture = StoredClassNamesFixture::open(core_stored_class_name_columns(), core_stored_class_name_json_columns());

    try {
        foreach (core_stored_class_name_columns() as $table => $columns) {
            foreach ($columns as $column) {
                $fixture->seed($table, $column, core_stored_class_name_values());
            }
        }

        foreach (core_stored_class_name_json_columns() as $table => $columns) {
            foreach ($columns as $column) {
                $fixture->seed($table, $column, core_stored_class_name_documents());
            }
        }

        $original = core_stored_class_names_snapshot($fixture);
        $migration = core_stored_class_names_migration();
        $migration->up();
        $forwarded = core_stored_class_names_snapshot($fixture);

        foreach (core_stored_class_name_columns() as $table => $columns) {
            foreach ($columns as $column) {
                expect($forwarded["{$table}.{$column}"])->toBe(['Laraplate\\Core\\Models\\User', ...StoredClassNamesFixture::FOREIGN_VALUES]);
            }
        }

        foreach (core_stored_class_name_json_columns() as $table => $columns) {
            foreach ($columns as $column) {
                expect(json_decode($forwarded["{$table}.{$column}"][0], true)['filters'][0]['morph_types'])->toBe(['Laraplate\\Core\\Models\\User'])
                    ->and(array_slice($forwarded["{$table}.{$column}"], 1))->toBe(array_slice(core_stored_class_name_documents(), 1));
            }
        }

        $migration->up();

        expect(core_stored_class_names_snapshot($fixture))->toBe($forwarded);

        $migration->down();

        expect(core_stored_class_names_snapshot($fixture))->toBe($original);
    } finally {
        $fixture->close();
    }
});

it('rewrites the version of the seeded anonymous-reader ACL, whose filters are JSON inside JSON', function (): void {
    $fixture = StoredClassNamesFixture::open([], ['core_versions' => ['contents']]);
    $acl_filters = ['filters' => [[
        'relation' => 'model',
        'morph_types' => ['Modules\\CMS\\Models\\Content'],
        'filters' => ['filters' => [['property' => 'valid_from', 'value' => '@now', 'operator' => '<=']], 'operator' => 'and'],
    ]], 'operator' => 'and'];
    $version = (string) json_encode([
        'id' => 5,
        'description' => 'Anonymous readers of the api read only what is published.',
        'filters' => (string) json_encode($acl_filters),
    ]);

    /**
     * @return list<string>
     */
    $morph_types = static function (string $document): array {
        $contents = json_decode($document, true);
        $filters = json_decode(is_array($contents) && is_string($contents['filters'] ?? null) ? $contents['filters'] : '', true);

        return is_array($filters) ? $filters['filters'][0]['morph_types'] : [];
    };

    try {
        expect($version)->toContain('Modules\\\\\\\\CMS');

        $fixture->seed('core_versions', 'contents', [$version]);
        $migration = core_stored_class_names_migration();

        $migration->up();
        $forwarded = $fixture->values('core_versions', 'contents');

        expect($morph_types($forwarded[0]))->toBe(['Laraplate\\CMS\\Models\\Content']);

        $migration->up();

        expect($fixture->values('core_versions', 'contents'))->toBe($forwarded);

        $migration->down();

        expect($fixture->values('core_versions', 'contents'))->toBe([$version]);
    } finally {
        $fixture->close();
    }
});

it('does nothing on a database without the tables', function (): void {
    $fixture = StoredClassNamesFixture::open([]);

    try {
        core_stored_class_names_migration()->up();
        core_stored_class_names_migration()->down();

        expect($fixture->connection->getSchemaBuilder()->getTableListing())->toBe([]);
    } finally {
        $fixture->close();
    }
});

it('logs how many documents of a JSON column it left whole because a part of them looks serialized', function (): void {
    $fixture = StoredClassNamesFixture::open([], ['core_acls' => ['filters']]);
    Log::spy();

    try {
        $fixture->seed('core_acls', 'filters', core_stored_class_name_documents());

        core_stored_class_names_migration()->up();

        Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['table' => 'core_acls', 'column' => 'filters', 'documents' => 1]);
    } finally {
        $fixture->close();
    }
});

it('logs how many documents of a JSON column it left whole on the way back too', function (): void {
    $fixture = StoredClassNamesFixture::open([], ['core_acls' => ['filters']]);

    try {
        $fixture->seed('core_acls', 'filters', [
            (string) json_encode(['filters' => [['relation' => 'model', 'morph_types' => ['Laraplate\\Core\\Models\\User']]]]),
            (string) json_encode(['filters' => [['relation' => 'model', 'morph_types' => [serialize(new Laraplate\Core\Models\User())]]]]),
        ]);
        Log::spy();

        core_stored_class_names_migration()->down();

        Log::shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['table' => 'core_acls', 'column' => 'filters', 'documents' => 1]);
    } finally {
        $fixture->close();
    }
});
