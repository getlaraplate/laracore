<?php

declare(strict_types=1);

use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\DynamicEntityService;

/*
 * The generic CRUD does not serve the history tables, to a superadmin either (D63): the history of a record is read
 * through the record, the snapshots of records deleted for good only from the backoffice page.
 */

beforeEach(function (): void {
    $superadmin = User::factory()->create();
    $superadmin->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));
    $this->actingAs($superadmin);
});

dataset('version entities', ['versions', 'version_sets', 'version_epochs']);

it('answers every CRUD operation on a history table as on an entity that does not exist', function (string $entity): void {
    $params = ['module' => 'core', 'entity' => $entity];

    $this->getJson(route('core.crud.list', $params))->assertNotFound();
    $this->getJson(route('core.crud.detail', $params) . '?id=1')->assertNotFound();
    $this->getJson(route('core.crud.search', $params))->assertNotFound();
    $this->postJson(route('core.crud.insert', $params), ['id' => 1])->assertNotFound();
    $this->patchJson(route('core.crud.replace', $params), ['id' => 1])->assertNotFound();
    $this->deleteJson(route('core.crud.delete', $params), ['id' => 1])->assertNotFound();
})->with('version entities');

it('refuses a dynamic entity built on a history table', function (string $table): void {
    config()->set('core.crud.dynamic_entities', true);
    DynamicEntityService::reset();

    try {
        $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => $table]))->assertNotFound();
    } finally {
        DynamicEntityService::reset();
    }
})->with(['core_versions', 'core_versions_sets', 'core_versions_epochs']);

it('still answers the history of a living record through the history route', function (): void {
    $record = User::factory()->create(['name' => 'Living']);

    $this->getJson(route('core.crud.history', ['module' => 'core', 'entity' => 'users']) . '?' . http_build_query(['id' => $record->id]))
        ->assertOk();
});
