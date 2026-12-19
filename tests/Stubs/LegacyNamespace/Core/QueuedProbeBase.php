<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

/**
 * The parent of QueuedProbe: its private property is serialized under a key that names this class.
 */
abstract class QueuedProbeBase
{
    public function __construct(private string $origin) {}

    public function origin(): string
    {
        return $this->origin;
    }
}
