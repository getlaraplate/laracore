<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

/**
 * Collects what the queued probe jobs saw of their own state when they ran or failed.
 */
final class QueuedProbeRecorder
{
    /**
     * @var list<array<string, mixed>>
     */
    public array $handled = [];

    /**
     * @var list<array<string, mixed>>
     */
    public array $failed = [];
}
