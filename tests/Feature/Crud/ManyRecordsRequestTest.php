<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laraplate\Core\Casts\ManyRecordsData;
use Laraplate\Core\Http\Requests\ModifyRequest;
use Laraplate\Core\Models\Role;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Models\User;
use Laraplate\Core\Support\CrudReadCaps;

beforeEach(function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($actor);

    foreach (['insert', 'update', 'delete', 'activate', 'inactivate', 'lock', 'unlock'] as $verb) {
        Route::post(sprintf('/__many/%s/{module}/{entity}', $verb), static function (ModifyRequest $request): array {
            if (! $request->isMany()) {
                return ['many' => false];
            }

            $data = $request->parsedMany();
            app()->instance('many.probe', $data);

            return ['many' => true, 'verb' => $data->verb, 'records' => $data->records];
        })->middleware('web');
    }
});

function manyProbed(): ManyRecordsData
{
    $data = app('many.probe');
    assert($data instanceof ManyRecordsData);

    return $data;
}

function manyProbe(mixed $test, string $verb, mixed $body): TestResponse
{
    return $test->postJson(sprintf('/__many/%s/core/settings', $verb), $body);
}

function manyProbeRaw(mixed $test, string $verb, string $json): TestResponse
{
    return $test->call('POST', sprintf('/__many/%s/core/settings', $verb), [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $json);
}

it('reads a JSON array as one body per record', function (): void {
    manyProbe($this, 'update', [['id' => 3, 'description' => 'a'], ['id' => 7, 'description' => 'b']])
        ->assertOk()
        ->assertJsonPath('many', true)
        ->assertJsonPath('verb', 'update')
        ->assertJsonPath('records', [['id' => 3, 'description' => 'a'], ['id' => 7, 'description' => 'b']]);
});

it('reads an object whose key is a list as one patch on each key', function (): void {
    manyProbe($this, 'update', ['id' => [3, 7], 'description' => 'x'])
        ->assertOk()
        ->assertJsonPath('many', true)
        ->assertJsonPath('records', [['description' => 'x', 'id' => 3], ['description' => 'x', 'id' => 7]]);
});

it('keeps a request with a scalar key as the single request it is', function (): void {
    manyProbe($this, 'update', ['id' => 3, 'description' => 'x'])
        ->assertOk()
        ->assertJsonPath('many', false);
});

it('reads a list of keys on every verb that names records', function (string $verb): void {
    manyProbe($this, $verb, ['id' => [3, 7]])
        ->assertOk()
        ->assertJsonPath('verb', $verb)
        ->assertJsonPath('records', [['id' => 3], ['id' => 7]]);
})->with(['update', 'delete', 'activate', 'inactivate', 'lock', 'unlock']);

it('reads a list of bodies on insert, and none of them needs a key', function (): void {
    manyProbe($this, 'insert', [['name' => 'a'], ['name' => 'b']])
        ->assertOk()
        ->assertJsonPath('verb', 'insert')
        ->assertJsonPath('records', [['name' => 'a'], ['name' => 'b']]);
});

it('refuses a body that does not name records, and writes nothing', function (string $verb, mixed $body): void {
    $response = manyProbe($this, $verb, $body)->assertUnprocessable();

    expect(array_keys($response->json('errors')))->each->toStartWith('records');
})->with([
    'an array of scalars' => ['update', [3, 7, 9]],
    'an element that is a list' => ['insert', [[1, 2]]],
    'an empty list of keys' => ['delete', ['id' => []]],
    'the same key twice' => ['update', [['id' => 3], ['id' => 3]]],
    'the same key twice in a list of keys' => ['delete', ['id' => [3, 3]]],
    'one key in two spellings' => ['delete', ['id' => [5, '5']]],
    'a key that is not a whole number' => ['delete', ['id' => [true]]],
    'a float string key' => ['delete', [['id' => '5.0']]],
    'a record without its key' => ['update', [['description' => 'x']]],
    'a list of keys on insert' => ['insert', ['id' => [1, 2], 'name' => 'x']],
]);

it('answers 422 above the configured cap and accepts the cap itself', function (): void {
    config()->set('core.crud.bulk_max_ids', 3);

    manyProbe($this, 'delete', ['id' => [1, 2, 3, 4]])->assertUnprocessable();
    manyProbe($this, 'delete', ['id' => [1, 2, 3]])->assertOk();
    manyProbe($this, 'delete', [['id' => 1], ['id' => 2], ['id' => 3], ['id' => 4]])->assertUnprocessable();
});

it('builds the single-record request of a record, validated as the single write validates it', function (): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['type' => 'string', 'value' => 'old', 'choices' => null]);

    manyProbe($this, 'update', [['id' => $setting->getKey(), 'description' => 'new']])->assertOk();
    $record = manyProbed()->forRecord(0);

    expect($record->changes)->toMatchArray(['id' => $setting->getKey(), 'description' => 'new'])
        ->and($record->model->getTable())->toBe($setting->getTable());
});

it('refuses, as a validation error of that record, what the model refuses on update', function (): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['type' => 'string', 'value' => 'old', 'choices' => null]);

    manyProbe($this, 'update', [['id' => $setting->getKey(), 'group_name' => str_repeat('x', 60)]])->assertOk();

    manyProbed()->forRecord(0);
})->throws(ValidationException::class);

it('validates the key only for the verbs that write no field', function (string $verb): void {
    manyProbe($this, $verb, ['id' => [11]])->assertOk();
    $record = manyProbed()->forRecord(0);

    expect($record->changes)->toMatchArray(['id' => 11]);
})->with(['delete', 'activate', 'inactivate', 'lock', 'unlock']);

it('reads the cap from the config with a default of 200 and a floor of 1', function (): void {
    expect(CrudReadCaps::bulkIds())->toBe(200);

    config()->set('core.crud.bulk_max_ids', 0);

    expect(CrudReadCaps::bulkIds())->toBe(1);
});

it('reads the bodies of a list as the single request reads them: trimmed, an empty string being null', function (): void {
    manyProbe($this, 'update', [['id' => 5, 'description' => '  x  '], ['id' => 6, 'description' => '']])
        ->assertOk()
        ->assertJsonPath('records', [['id' => 5, 'description' => 'x'], ['id' => 6, 'description' => null]]);

    manyProbe($this, 'update', ['id' => [5, 6], 'description' => '  x  '])
        ->assertOk()
        ->assertJsonPath('records', [['description' => 'x', 'id' => 5], ['description' => 'x', 'id' => 6]]);
});

it('reads an empty array as the single request with no fields it has always been', function (string $verb, string $field): void {
    $response = manyProbe($this, $verb, [])->assertUnprocessable();

    expect(array_keys($response->json('errors')))->toContain($field)
        ->and(array_keys($response->json('errors')))->not->toContain('records');
})->with([
    'update' => ['update', 'id'],
    'delete' => ['delete', 'id'],
]);

it('counts a float spelling of a key as the same record', function (): void {
    $response = manyProbeRaw($this, 'update', '[{"id":5,"description":"a"},{"id":5.0,"description":"b"}]')->assertUnprocessable();

    expect(array_keys($response->json('errors')))->toContain('records');
});

it('reads a float key that is a whole number as an integer', function (): void {
    manyProbeRaw($this, 'update', '[{"id":5.0,"description":"a"}]')
        ->assertOk()
        ->assertJsonPath('records.0.id', 5);
});

it('refuses a record that names its own connection', function (): void {
    $response = manyProbe($this, 'update', [['id' => 3, 'description' => 'a', 'connection' => 'other']])->assertUnprocessable();

    expect(array_keys($response->json('errors')))->toContain('records.0.connection');
});

it('does not count the key an insert carries on an incrementing model as a repeat', function (): void {
    manyProbe($this, 'insert', [['id' => 9, 'name' => 'a'], ['id' => 9, 'name' => 'b']])
        ->assertOk()
        ->assertJsonPath('many', true);
});
