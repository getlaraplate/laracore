<?php

declare(strict_types=1);

namespace Laraplate\Core\Overrides;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Queue\CallQueuedHandler as LaravelCallQueuedHandler;
use Laraplate\Core\Support\LegacySerializedPayload;
use Override;
use RuntimeException;

/**
 * Laravel's queue handler, with the old class names of a command queued before the rename forwarded before it is
 * unserialized, plain or encrypted, on every driver, retries of `failed_jobs` included.
 *
 * Without this a private property of such a command stays uninitialized: PHP keys it by the old class name, which
 * no longer declares it once the old name is an alias. Core binds this class in place of Laravel's, which the queue
 * resolves from the container for every `Illuminate\Queue\CallQueuedHandler@call` job and for failed().
 */
final class CallQueuedHandler extends LaravelCallQueuedHandler
{
    public function __construct(Dispatcher $dispatcher, Container $container, private readonly LegacySerializedPayload $payload)
    {
        parent::__construct($dispatcher, $container);
    }

    /**
     * Get the command from the given payload, its old class names forwarded.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws RuntimeException
     */
    #[Override]
    protected function getCommand(array $data): mixed
    {
        $command = $data['command'] ?? null;

        if (! is_string($command)) {
            throw new RuntimeException('Unable to extract job payload.');
        }

        if (str_starts_with($command, 'O:')) {
            return unserialize($this->payload->forward($command));
        }

        if ($this->container->bound(Encrypter::class)) {
            $decrypted = $this->container->make(Encrypter::class)->decrypt($command);

            if (! is_string($decrypted)) {
                throw new RuntimeException('Unable to extract job payload.');
            }

            return unserialize($this->payload->forward($decrypted));
        }

        throw new RuntimeException('Unable to extract job payload.');
    }
}
