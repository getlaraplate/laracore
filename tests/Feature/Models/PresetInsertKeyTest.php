<?php

declare(strict_types=1);

use App\Casts\EntityType;
use App\Models\Entity;
use App\Models\Preset;
use Laraplate\Core\Services\PresetVersioningService;

it('gives a new preset the key of its own row while the insert trigger writes a presettable', function (): void {
    $entity = Entity::query()->create(['name' => 'key_entity_' . uniqid(), 'type' => EntityType::Pages]);
    $first = Preset::query()->create(['entity_id' => $entity->id, 'name' => 'key_first_' . uniqid()]);
    // A second presettable row puts the presettables identity ahead of the presets one.
    resolve(PresetVersioningService::class)->createVersion($first);
    $name = 'key_second_' . uniqid();

    $second = Preset::query()->create(['entity_id' => $entity->id, 'name' => $name]);

    expect((int) $second->getKey())->toBe((int) Preset::query()->where('name', $name)->value('id'))
        ->and((int) $first->getKey())->toBe((int) Preset::query()->where('name', $first->name)->value('id'));
})->group('engines');
