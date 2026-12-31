<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Laraplate\Core\Helpers\HelpersCache;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Tag;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\DynamicEntityService;
use Symfony\Component\Finder\Exception\AccessDeniedException;

/*
 * The generic CRUD answers 404 for an entity that does not exist, and only for that: a fault met while looking for it
 * stays a reported error.
 */

beforeEach(function (): void {
    DynamicEntityService::reset();

    $superadmin = User::factory()->create();
    $superadmin->assignRole(Role::findOrCreate(config('permission.roles.superadmin'), 'web'));
    $this->actingAs($superadmin);
    Exceptions::fake();
});

afterEach(function (): void {
    HelpersCache::clearModels();
    DynamicEntityService::reset();
});

it('answers 404 for an entity that does not exist', function (bool $dynamic_entities): void {
    config()->set('core.crud.dynamic_entities', $dynamic_entities);

    $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'nowhere']))->assertNotFound();
    $this->getJson(route('core.crud.detail', ['module' => 'core', 'entity' => 'nowhere', 'id' => 1]))->assertNotFound();
    $this->postJson(route('core.crud.insert', ['module' => 'core', 'entity' => 'nowhere']), ['name' => 'a'])->assertNotFound();

    Exceptions::assertNothingReported();
})->with(['no model' => false, 'no model and no table' => true]);

it('reports a fault of the model discovery instead of answering 404', function (): void {
    HelpersCache::clearModels();
    File::partialMock()->shouldReceive('allFiles')->andThrow(new AccessDeniedException('The Models folder cannot be read.'));

    $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'tags']))->assertInternalServerError();

    Exceptions::assertReported(AccessDeniedException::class);
});

it('reads the entity of the address, whatever the input calls entity', function (): void {
    $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'nowhere']) . '?entity=tags')->assertNotFound();
    $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'tags']) . '?entity=users')
        ->assertOk()
        ->assertJsonPath('meta.class', Tag::class);
});
