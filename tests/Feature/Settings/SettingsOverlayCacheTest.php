<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Models\Setting;
use Laraplate\Core\Services\PerModelSettingResolver;

beforeEach(function (): void {
    foreach (range(1, 5) as $group) {
        foreach (range(1, 10) as $index) {
            Setting::query()->withoutGlobalScopes()->create([
                'name' => sprintf('overlaytest%d.key%d', $group, $index),
                'group_name' => 'overlaygroup' . $group,
                'module' => 'Core',
                'description' => 'Overlay cache test setting',
                'type' => SettingTypeEnum::String,
                'value' => sprintf('value-%d-%d', $group, $index),
            ]);
        }
    }

    Route::middleware('web')->get('/settings-overlay-probe', static fn () => response()->json([
        'value' => config('core.overlaytest3.key7'),
    ]))->name('settings.overlay.probe');
});

/**
 * @return list<string>
 */
function overlay_settings_queries(Closure $callback): array
{
    $queries = [];
    DB::listen(static function ($query) use (&$queries): void {
        if (str_contains($query->sql, CoreTables::Settings->value)) {
            $queries[] = $query->sql;
        }
    });

    $callback();

    return $queries;
}

it('serves the overlay from one cache entry without touching the groups or the database', function (): void {
    $this->get('/settings-overlay-probe')->assertOk()->assertJson(['value' => 'value-3-7']);
    app()->forgetScopedInstances();

    $resolver = Mockery::mock(PerModelSettingResolver::class)->makePartial();
    $resolver->shouldNotReceive('group');
    $resolver->shouldNotReceive('collection');
    app()->instance(PerModelSettingResolver::class, $resolver);

    $queries = overlay_settings_queries(function (): void {
        $this->get('/settings-overlay-probe')->assertOk()->assertJson(['value' => 'value-3-7']);
    });

    expect($queries)->toBe([]);
});

it('invalidates the overlay when a setting is saved', function (): void {
    $this->get('/settings-overlay-probe')->assertOk()->assertJson(['value' => 'value-3-7']);

    Setting::query()->withoutGlobalScopes()->where('name', 'overlaytest3.key7')->firstOrFail()
        ->forceFill(['value' => 'changed'])->save();
    app()->forgetScopedInstances();

    $this->get('/settings-overlay-probe')->assertOk()->assertJson(['value' => 'changed']);
});
