<?php

declare(strict_types=1);

use Laraplate\Core\Events\ModificationRequiresModeration;
use Laraplate\Core\Models\Modification;

it('treats missing pre-processing requirements as already complete', function (): void {
    $event = new ModificationRequiresModeration(new Modification());

    expect($event->allPreProcessingCompleted())->toBeTrue();
});

it('tracks pre-processing orchestration like model indexing', function (): void {
    $modification = new Modification();
    $event = new ModificationRequiresModeration($modification);

    $event->addRequiredPreProcessing('ai_approval');
    $event->markPreProcessingCompleted('ai_approval');

    expect($event->allPreProcessingCompleted())->toBeTrue()
        ->and($event->isHandled())->toBeFalse();

    $event->markAsHandled();

    expect($event->isHandled())->toBeTrue();
});
