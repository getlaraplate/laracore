<?php

declare(strict_types=1);

namespace Laraplate\Core\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Laraplate\Core\Import\Enums\ImportSessionStatus;
use Laraplate\Core\Import\Events\ImportSessionFailed;
use Laraplate\Core\Import\Support\ImportRunner;
use Laraplate\Core\Models\ImportSession;
use Throwable;

/**
 * Runs one bulk import in the background via {@see ImportRunner}. Kept thin: the
 * runner owns streaming, chunked commits and the per-row failure report; the job
 * only marks the session failed and fires {@see ImportSessionFailed} if the run
 * aborts before finishing. Supervised on the `imports` queue; a retry resumes
 * from the session's persisted `processed_rows`.
 */
final class ProcessImportSessionJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $maxExceptions = 3;

    public int $timeout;

    public function __construct(public readonly int $importSessionId)
    {
        $this->timeout = (int) config('core.import.job_timeout_seconds', 570);
        $this->onQueue('imports');
    }

    public function handle(ImportRunner $runner): void
    {
        $session = ImportSession::query()->find($this->importSessionId);

        if ($session === null || $session->status->isTerminal()) {
            return;
        }

        $runner->process($session);
    }

    public function failed(Throwable $exception): void
    {
        $session = ImportSession::query()->find($this->importSessionId);

        if ($session === null || $session->status->isTerminal()) {
            return;
        }

        $session->forceFill([
            'status' => ImportSessionStatus::Failed,
            'finished_at' => now(),
        ])->save();

        ImportSessionFailed::dispatch($session, mb_substr($exception->getMessage(), 0, 1000));
    }
}
