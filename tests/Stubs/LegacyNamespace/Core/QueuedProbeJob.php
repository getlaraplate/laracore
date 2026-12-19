<?php

declare(strict_types=1);

namespace Laraplate\Core\LegacyNamespaceProbe;

use Throwable;

/**
 * A queued command whose state is private, so it survives a payload written under the old root only when the
 * mangled property keys are rewritten too.
 */
final class QueuedProbeJob
{
    public function __construct(private QueuedProbe $probe, private readonly string $reference) {}

    public function handle(QueuedProbeRecorder $recorder): void
    {
        $recorder->handled[] = $this->state();
    }

    public function failed(Throwable $exception): void
    {
        resolve(QueuedProbeRecorder::class)->failed[] = [...$this->state(), 'exception' => $exception->getMessage()];
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return [
            'class' => $this->probe::class,
            'id' => $this->probe->id(),
            'token' => $this->probe->token(),
            'tags' => $this->probe->tags(),
            'origin' => $this->probe->origin(),
            'kind' => $this->probe->kind,
            'reference' => $this->reference,
        ];
    }
}
