<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Services\Crud\CrudService;
use Symfony\Component\HttpFoundation\Response;

/**
 * The CRUD controller maps each failure onto a status. These cases used to share one
 * arm answering 304, which carries no body by specification, so the reason for the
 * refusal never reached the caller.
 */
function errorMappingActor(): User
{
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('superadmin', 'web'));

    test()->actingAs($actor);

    return $actor;
}

/**
 * The CRUD service fails the list with a database error carrying its SQL and bindings, as a query naming a missing
 * column does.
 */
function errorMappingFailingQuery(): void
{
    $service = Mockery::mock(CrudService::class);
    $service->shouldReceive('list')->once()->andThrow(new QueryException(
        'sqlite',
        'select * from "core_settings" where "errmap_no_such_column" = ?',
        ['errmap-binding'],
        new PDOException('no such column: errmap_no_such_column'),
    ));
    app()->instance(CrudService::class, $service);
}

it('answers 400 with the reason when the criteria name something that is not a relation', function (): void {
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();

    // QueryBuilder::assertAggregateRelation raises this for an aggregate over a name
    // that is not an Eloquent relation. It is an InvalidArgumentException, and so a
    // LogicException, which is how it used to reach the 304 arm and lose its message.
    $service = Mockery::mock(CrudService::class);
    $service->shouldReceive('list')->once()->andThrow(new InvalidArgumentException(
        "Aggregate 'not_a_relation' is not an Eloquent relation on Setting, so it cannot be counted or summed.",
    ));
    app()->instance(CrudService::class, $service);

    $response = $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']));

    $response->assertStatus(Response::HTTP_BAD_REQUEST);

    // The whole point of the split: the explanation has to survive into the payload.
    expect((string) $response->json('error'))->toContain('not_a_relation');
});

it('answers 403 when the deployment declares the class unlockable by nobody', function (): void {
    errorMappingActor();

    // Not a permission problem and not a conflict: no caller, however privileged, can lift a lock
    // on a class configured this way, so the answer must not invite a retry.
    config()->set('core.locking.unlock_allowed', false);
    config()->set('core.locking.can_be_unlocked', []);

    $target = User::factory()->create();
    $target->lock();

    $response = $this->patchJson(
        route('core.crud.unlock', ['module' => 'core', 'entity' => 'users']),
        ['id' => $target->id],
    );

    $response->assertStatus(Response::HTTP_FORBIDDEN);

    expect($target->fresh()?->isLocked())->toBeTrue();
});

it('answers 500 and reports a broken invariant instead of calling it "not modified"', function (): void {
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();

    $service = Mockery::mock(CrudService::class);
    $service->shouldReceive('list')->once()->andThrow(new LogicException('The version set scope was lost.'));
    app()->instance(CrudService::class, $service);

    $response = $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']));

    $response->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
});

it('answers a server error without the database message when debug is off, and reports it', function (): void {
    config()->set('app.debug', false);
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();
    errorMappingFailingQuery();

    $response = $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']));

    $response->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
    expect($response->getContent())->not->toContain('errmap_no_such_column')
        ->and($response->getContent())->not->toContain('errmap-binding')
        ->and($response->json('error'))->toBe('Internal Server Error');
});

it('keeps the server error message for a developer when debug is on', function (): void {
    config()->set('app.debug', true);
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();
    errorMappingFailingQuery();

    $response = $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']));

    $response->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
    expect((string) $response->json('error'))->toContain('errmap_no_such_column');
});

it('answers a server error of any controller built on the response builder without its message when debug is off', function (): void {
    config()->set('app.debug', false);
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();

    $service = Mockery::mock(CrudService::class);
    $service->shouldReceive('list')->once()->andThrow(new LogicException('errmap internal detail'));
    app()->instance(CrudService::class, $service);

    $response = $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']));

    $response->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);
    expect($response->getContent())->not->toContain('errmap internal detail');
});

it('reports the failed query, so that a server error leaves a trace in the logs', function (): void {
    Exceptions::fake();
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();
    errorMappingFailingQuery();

    $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']))
        ->assertStatus(Response::HTTP_INTERNAL_SERVER_ERROR);

    Exceptions::assertReported(QueryException::class);
});

it('answers 409 when a unique key is already taken, without the SQL and without reporting a fault', function (): void {
    Exceptions::fake();
    config()->set('app.debug', false);
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();

    $service = Mockery::mock(CrudService::class);
    $service->shouldReceive('list')->once()->andThrow(new UniqueConstraintViolationException(
        'sqlite',
        'insert into "core_settings" ("name") values (?)',
        ['errmap-binding'],
        new PDOException('UNIQUE constraint failed: core_settings.name'),
    ));
    app()->instance(CrudService::class, $service);

    $response = $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']));

    $response->assertStatus(Response::HTTP_CONFLICT);
    expect($response->getContent())->not->toContain('errmap-binding')
        ->and($response->getContent())->not->toContain('core_settings');

    Exceptions::assertNotReported(UniqueConstraintViolationException::class);
});

it('answers 422 with the message of each field when a model rule refuses the write', function (): void {
    errorMappingActor();
    Setting::factory()->persistedWithoutApprovalCapture()->create();

    $service = Mockery::mock(CrudService::class);
    $service->shouldReceive('list')->once()->andThrow(ValidationException::withMessages([
        'slug' => ['The slug is already taken.'],
        'valid_to' => ['The end must follow the start.'],
    ]));
    app()->instance(CrudService::class, $service);

    $response = $this->getJson(route('core.crud.list', ['module' => 'core', 'entity' => 'settings']));

    $response->assertStatus(Response::HTTP_UNPROCESSABLE_ENTITY);
    expect($response->json('data.errors.slug'))->toBe(['The slug is already taken.'])
        ->and($response->json('data.errors.valid_to'))->toBe(['The end must follow the start.']);
});
