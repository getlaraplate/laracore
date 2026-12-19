<?php

declare(strict_types=1);

namespace Laraplate\Core\Listeners;

use Laraplate\Core\Media\MediaMetadataService;
use Laraplate\Core\Models\Media;
use Spatie\MediaLibrary\MediaCollections\Events\MediaHasBeenAddedEvent;

/**
 * Spatie saves the media row first and copies the file afterwards, so the `created` observer finds no file
 * for a fresh upload. This runs once the file is in place and writes the metadata and the `content_hash`.
 */
final readonly class WriteMediaMetadataWhenAdded
{
    public function __construct(private MediaMetadataService $service) {}

    public function handle(MediaHasBeenAddedEvent $event): void
    {
        if ($event->media instanceof Media) {
            $this->service->writeFor($event->media);
        }
    }
}
