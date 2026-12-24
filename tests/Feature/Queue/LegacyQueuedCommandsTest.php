<?php

declare(strict_types=1);

// rename-module-namespace: skip-file

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Queue\CallQueuedHandler as LaravelCallQueuedHandler;
use Illuminate\Queue\Jobs\SyncJob;
use Laraplate\Core\LegacyNamespaceProbe\Probe;
use Laraplate\Core\LegacyNamespaceProbe\ProbeKind;
use Laraplate\Core\LegacyNamespaceProbe\QueuedModelProbeJob;
use Laraplate\Core\LegacyNamespaceProbe\QueuedProbe;
use Laraplate\Core\LegacyNamespaceProbe\QueuedProbeJob;
use Laraplate\Core\LegacyNamespaceProbe\QueuedProbeRecorder;
use Laraplate\Core\Models\User;
use Laraplate\Core\Overrides\CallQueuedHandler;
use Laraplate\Core\Tests\Stubs\LegacySerializedFixture;

/*
 * A job queued before the rename names its classes under the old root, private property keys included. The queue
 * handler Core binds rewrites those names before it unserializes the command, so the job runs, or fails, with all of
 * its state, on every driver.
 */

beforeEach(function (): void {
    app()->instance(QueuedProbeRecorder::class, new QueuedProbeRecorder());
});

function legacy_queued_probe_job(): QueuedProbeJob
{
    return new QueuedProbeJob(
        new QueuedProbe(7, 'tok-7', ['x'], ProbeKind::Queued, new Probe(), [], Probe::class, 'cli'),
        'ref-7',
    );
}

/**
 * The payload a worker of the old code pushed for a command: the queue handler and the command under its old names.
 *
 * @return array{job: string, data: array{commandName: string, command: string}}
 */
function legacy_queued_payload(object $command, bool $encrypted = false): array
{
    $serialized = LegacySerializedFixture::asOld(serialize($command));

    return [
        'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data' => [
            'commandName' => str_replace('Laraplate\\Core\\', 'Modules\\Core\\', $command::class),
            'command' => $encrypted ? app(Encrypter::class)->encrypt($serialized) : $serialized,
        ],
    ];
}

/**
 * @param  array{job: string, data: array{commandName: string, command: string}}  $payload
 */
function fire_legacy_queued_payload(array $payload): void
{
    (new SyncJob(app(), json_encode($payload, JSON_THROW_ON_ERROR), 'sync', 'default'))->fire();
}

/**
 * @return array<string, mixed>
 */
function legacy_queued_probe_state(): array
{
    return [
        'class' => QueuedProbe::class,
        'id' => 7,
        'token' => 'tok-7',
        'tags' => ['x'],
        'origin' => 'cli',
        'kind' => ProbeKind::Queued,
        'reference' => 'ref-7',
    ];
}

it('binds the queue handler that forwards old class names', function (): void {
    expect(app(LaravelCallQueuedHandler::class))->toBeInstanceOf(CallQueuedHandler::class);
});

it('runs a command queued under the old root with all of its private state', function (bool $encrypted): void {
    $payload = legacy_queued_payload(legacy_queued_probe_job(), $encrypted);

    expect($payload['data']['command'])->not->toContain('Laraplate\\Core\\');

    fire_legacy_queued_payload($payload);

    expect(app(QueuedProbeRecorder::class)->handled)->toBe([legacy_queued_probe_state()]);
})->with([
    'plain payload' => [false],
    'encrypted payload' => [true],
]);

it('calls failed() of a command queued under the old root with all of its private state', function (bool $encrypted): void {
    $payload = legacy_queued_payload(legacy_queued_probe_job(), $encrypted);

    app(LaravelCallQueuedHandler::class)->failed($payload['data'], new RuntimeException('boom'), 'uuid-7');

    expect(app(QueuedProbeRecorder::class)->failed)->toBe([[...legacy_queued_probe_state(), 'exception' => 'boom']]);
})->with([
    'plain payload' => [false],
    'encrypted payload' => [true],
]);

it('restores the model of a SerializesModels command queued under the old root', function (): void {
    $user = User::factory()->create();
    $payload = legacy_queued_payload(new QueuedModelProbeJob($user));

    expect($payload['data']['command'])->toContain('"Modules\\Core\\Models\\User"');

    fire_legacy_queued_payload($payload);

    expect(app(QueuedProbeRecorder::class)->handled)->toBe([['class' => User::class, 'key' => $user->getKey()]]);
});
