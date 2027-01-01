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
use Laraplate\Core\Import\Exceptions\ImportNotAllowedException;
use Laraplate\Core\Import\Support\ImportFailureClassifier;
use Laraplate\Core\Import\Support\ImportRunner;
use Laraplate\Core\Models\ImportSession;
use Throwable;

/**
 * Runs one bulk import in the background via {@see ImportRunner}. Kept thin: the
 * runner owns streaming, chunked commits and the per-row failure report; the job
 * only marks the session failed and fires {@see ImportSessionFailed} if the run
 * aborts before finishing. Supervised on the `imports` queue; a retry resumes
 * from the session's persisted `processed_rows`.
 *
 * The import runs as the author of the session, with what they hold when it runs, whoever launched it. When they may
 * not import the entity any more the session is failed at once: a retry would get the same answer.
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

        try {
            $runner->processAsAuthor($session);
        } catch (ImportNotAllowedException $exception) {
            $this->markFailed($session, $exception->getMessage());
        }
    }

    public function failed(Throwable $exception): void
    {
        $session = ImportSession::query()->find($this->importSessionId);

        if ($session === null || $session->status->isTerminal()) {
            return;
        }

        $this->markFailed($session, resolve(ImportFailureClassifier::class)->messageForReport($exception));
    }

    private function markFailed(ImportSession $session, string $reason): void
    {
        $session->forceFill([
            'status' => ImportSessionStatus::Failed,
            'finished_at' => now(),
        ])->save();

        ImportSessionFailed::dispatch($session, mb_substr($reason, 0, 1000));
    }
}
