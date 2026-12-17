<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Modules\Core\Http\Requests\BulkRequest;
use Modules\Core\Models\Role;
use Modules\Core\Models\Setting;
use Modules\Core\Models\User;
use Modules\Core\Support\CrudReadCaps;

beforeEach(function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(Role::findOrCreate('superadmin', 'web'));
    $this->actingAs($actor);

    Route::post('/__bulk-probe/{module}/{entity}', static function (BulkRequest $request): array {
        $data = $request->parsed();

        return ['operation' => $data->operation, 'ids' => $data->ids, 'changes' => $data->changes];
    })->middleware('web');
});

/**
 * @param  array<string, mixed>  $body
 */
function bulkProbe(mixed $test, array $body): Illuminate\Testing\TestResponse
{
    return $test->postJson('/__bulk-probe/core/settings', $body);
}

it('refuses an unknown operation', function (): void {
    bulkProbe($this, ['operation' => 'approve', 'ids' => [1]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['operation']);
});

it('refuses update without changes', function (): void {
    bulkProbe($this, ['operation' => 'update', 'ids' => [1]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['changes']);
});

it('answers 422 above the configured cap', function (): void {
    config()->set('core.crud.bulk_max_ids', 3);

    bulkProbe($this, ['operation' => 'inactivate', 'ids' => [1, 2, 3, 4]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ids']);

    bulkProbe($this, ['operation' => 'inactivate', 'ids' => [1, 2, 3]])->assertOk();
});

it('reads the cap from the config with a default of 200 and a floor of 1', function (): void {
    expect(CrudReadCaps::bulkIds())->toBe(200);

    config()->set('core.crud.bulk_max_ids', 0);

    expect(CrudReadCaps::bulkIds())->toBe(1);
});

it('refuses an empty list of ids and an id that is not a key', function (): void {
    bulkProbe($this, ['operation' => 'delete', 'ids' => []])->assertUnprocessable()->assertJsonValidationErrors(['ids']);
    bulkProbe($this, ['operation' => 'delete', 'ids' => ['abc']])->assertUnprocessable()->assertJsonValidationErrors(['ids.0']);
});

it('de-duplicates ids and keeps their order', function (): void {
    bulkProbe($this, ['operation' => 'activate', 'ids' => [5, 3, 5, 9, 3]])
        ->assertOk()
        ->assertJsonPath('ids', [5, 3, 9]);
});

it('builds the single-record request of an id, validated as the single write validates it', function (): void {
    $setting = Setting::factory()->persistedWithoutApprovalCapture()->create(['type' => 'string', 'value' => 'old', 'choices' => null]);
    $captured = null;
    Route::post('/__bulk-for-record/{module}/{entity}', static function (BulkRequest $request) use (&$captured): array {
        $captured = $request->parsed();

        return [];
    })->middleware('web');

    $this->postJson('/__bulk-for-record/core/settings', ['operation' => 'update', 'ids' => [$setting->getKey()], 'changes' => ['description' => 'new']])->assertOk();
    $record = $captured->forRecord($setting->getKey());

    expect($record->changes)->toMatchArray(['id' => $setting->getKey(), 'description' => 'new'])
        ->and($record->model->getTable())->toBe($setting->getTable());
});

it('reads one id once whatever its representation', function (): void {
    bulkProbe($this, ['operation' => 'delete', 'ids' => [5, '5', 7]])
        ->assertOk()
        ->assertJsonPath('ids', [5, 7]);
});

it('refuses an id that is not a whole number written as such', function (mixed $id): void {
    bulkProbe($this, ['operation' => 'delete', 'ids' => [$id]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ids.0']);
})->with([
    'a boolean' => [true],
    'a float string' => ['5.0'],
]);
