<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Laraplate\Core\Helpers\ModuleDatabaseActivator;
use Laraplate\Core\Overrides\CustomSoftDeletingScope;
use Laraplate\Core\Tests\Stubs\SoftDeletes\ModuleDatabaseActivatorAffinityModel;
use Laraplate\Core\Tests\Stubs\SoftDeletesStubModel;

it('boots soft deletes trait without a database connection resolver', function (): void {
    Model::clearBootedModels();
    Model::unsetConnectionResolver();

    new SoftDeletesStubModel;

    expect(SoftDeletesStubModel::hasGlobalScope(CustomSoftDeletingScope::class))->toBeTrue();
});

it('returns false from checkModulesTable when the database is not bound', function (): void {
    $app = app();
    $had_db = $app->bound('db');
    $db = $had_db ? $app->make('db') : null;

    if ($had_db) {
        $app->offsetUnset('db');
    }

    try {
        expect(ModuleDatabaseActivator::checkModulesTable())->toBeFalse();
    } finally {
        if ($had_db && $db !== null) {
            $app->instance('db', $db);
        }
    }
});

it('checks the configured model table and connection without the Eloquent resolver', function (): void {
    $manager = app('db');
    $resolver = Model::getConnectionResolver();
    $original_model = ModuleDatabaseActivator::$MODEL_NAME;

    config()->set('database.connections.module_activator_affinity', [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'prefix' => '',
    ]);

    $manager->purge('module_activator_affinity');
    $manager->connection('module_activator_affinity')->getSchemaBuilder()->create(
        'custom_module_settings',
        fn (Blueprint $table) => $table->id(),
    );

    Cache::forget('modules_db_activator_checked');
    ModuleDatabaseActivator::$MODEL_NAME = ModuleDatabaseActivatorAffinityModel::class;
    Model::unsetConnectionResolver();

    try {
        expect(ModuleDatabaseActivator::checkModulesTable())->toBeTrue();
    } finally {
        ModuleDatabaseActivator::$MODEL_NAME = $original_model;
        Cache::forget('modules_db_activator_checked');

        if ($resolver !== null) {
            Model::setConnectionResolver($resolver);
        }

        $manager->purge('module_activator_affinity');
    }
});
