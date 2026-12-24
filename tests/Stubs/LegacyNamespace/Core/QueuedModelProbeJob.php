<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

use Illuminate\Queue\SerializesModels;
use Laraplate\Core\Models\User;

/**
 * A queued command holding a model in private state: SerializesModels stores the model's class name as a string.
 */
final class QueuedModelProbeJob
{
    use SerializesModels;

    public function __construct(private User $user) {}

    public function handle(QueuedProbeRecorder $recorder): void
    {
        $recorder->handled[] = ['class' => $this->user::class, 'key' => $this->user->getKey()];
    }
}
