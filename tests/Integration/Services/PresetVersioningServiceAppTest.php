<?php

declare(strict_types=1);

use App\Casts\EntityType;
use App\Models\Entity;
use Laraplate\Core\Models\Preset;
use Laraplate\Core\Services\PresetVersioningService;

it('uses default core preset and entity classes on the base pivot', function (): void {
    $presettable = new class extends Laraplate\Core\Models\Pivot\Presettable {};
    $preset_method = new ReflectionMethod(Laraplate\Core\Models\Pivot\Presettable::class, 'presetModelClass');
    $entity_method = new ReflectionMethod(Laraplate\Core\Models\Pivot\Presettable::class, 'entityModelClass');

    expect($preset_method->invoke($presettable))->toBe(Preset::class)
        ->and($entity_method->invoke($presettable))->toBe(Laraplate\Core\Models\Entity::class);
});

it('creates versions using the App presettable class for app-level presets', function (): void {
    $entity = Entity::query()->create([
        'name' => 'app_entity_' . uniqid(),
        'type' => EntityType::Pages,
    ]);

    $preset = App\Models\Preset::query()->create([
        'entity_id' => $entity->id,
        'name' => 'app_preset_' . uniqid(),
    ]);

    $service = resolve(PresetVersioningService::class);
    $version = $service->createVersion($preset);

    expect($version)->toBeInstanceOf(App\Models\Pivot\Presettable::class)
        ->and($version->preset_id)->toBe($preset->id);
});
