<?php

declare(strict_types=1);

namespace Laraplate\Core\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Laraplate\Core\Contracts\OutboxPublisher;
use Laraplate\Core\Models\OutboxEvent;
use Throwable;

final class PublishOutboxEventJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /**
     * @var list<int>
     */
    public array $backoff = [30, 60, 120, 300];

    public ?string $connectionName = null;

    public function __construct(
        public readonly int $outboxEventId,
        ?string $connectionName = null,
    ) {
        $this->connectionName = $connectionName;
        $this->onQueue('outbox');
    }

    public function uniqueId(): string
    {
        return $this->resolveConnectionName() . ':' . $this->outboxEventId;
    }

    public function handle(OutboxPublisher $publisher): void
    {
        $event = (new OutboxEvent)
            ->setConnection($this->resolveConnectionName())
            ->newQuery()
            ->find($this->outboxEventId);

        if ($event === null || $event->published_at !== null) {
            return;
        }

        try {
            $publisher->publish($event);

            $event->forceFill([
                'published_at' => now(),
                'publish_attempts' => $event->publish_attempts + 1,
                'last_error' => null,
            ])->save();
        } catch (Throwable $exception) {
            $event->forceFill([
                'publish_attempts' => $event->publish_attempts + 1,
                'last_error' => mb_substr($exception->getMessage(), 0, 65535),
            ])->save();

            throw $exception;
        }
    }

    private function resolveConnectionName(): string
    {
        $connection_name = mb_trim((string) $this->connectionName);

        if ($connection_name !== '') {
            return $connection_name;
        }

        return (string) (new OutboxEvent)->getConnection()->getName();
    }
}
