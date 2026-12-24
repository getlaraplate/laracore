<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Laraplate\Core\Models\Entity;

it('relates every entity to the preset class next to it, whatever root its module declares', function (): void {
    $entities = models(false, filter: static fn (string $class): bool => is_subclass_of($class, Entity::class));

    expect($entities)->not->toBeEmpty();

    foreach ($entities as $entity_class) {
        $related = new $entity_class()->presets()->getRelated()::class;

        expect(Str::beforeLast($related, '\\'))->toBe(Str::beforeLast($entity_class, '\\'))
            ->and(class_basename($related))->toBe('Preset');
    }
});
