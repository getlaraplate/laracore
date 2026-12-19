<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Support;

use JsonException;
use Laraplate\Core\Import\Enums\ImportFailureKind;
use Laraplate\Core\Import\Exceptions\ImportRunStoppedException;
use Laraplate\Core\Import\ValueObjects\ImportFailure;
use RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * The outcome of one bulk import run: what was created, updated, left alone or
 * kept because it was edited locally, and every record that failed.
 *
 * One instance serves a run. The import command starts it and prints it; the
 * importer records each outcome and hands it each failure. The report also owns
 * when a run stops on its own: on a systemic error, on the first failure with
 * `--fail-fast`, or once one error signature reaches `--max-same-error`, counted
 * over the whole run, so a success in between does not reset it.
 */
final class ImportFailureReport
{
    public const int DEFAULT_MAX_SAME_ERROR = 10;

    private const array EMPTY_COUNTS = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'kept_locally' => 0, 'skipped' => 0, 'failed' => 0];

    private int $max_same_error = self::DEFAULT_MAX_SAME_ERROR;

    private bool $fail_fast = false;

    private ?OutputInterface $output = null;

    /**
     * @var array{created: int, updated: int, unchanged: int, kept_locally: int, skipped: int, failed: int}
     */
    private array $counts = self::EMPTY_COUNTS;

    /**
     * @var list<ImportFailure>
     */
    private array $failures = [];

    /**
     * @var array<string, int>
     */
    private array $signature_counts = [];

    /**
     * @var list<array{resource: string, external_id: string}>
     */
    private array $kept_locally = [];

    private ?string $stop_reason = null;

    /**
     * Starts a run from zero. The output, when given, receives one line per failure as it happens.
     */
    public function start(int $maxSameError = self::DEFAULT_MAX_SAME_ERROR, bool $failFast = false, ?OutputInterface $output = null): void
    {
        $this->max_same_error = max(1, $maxSameError);
        $this->fail_fast = $failFast;
        $this->output = $output;
        $this->counts = self::EMPTY_COUNTS;
        $this->failures = [];
        $this->signature_counts = [];
        $this->kept_locally = [];
        $this->stop_reason = null;
    }

    public function created(): void
    {
        $this->counts['created']++;
    }

    public function updated(): void
    {
        $this->counts['updated']++;
    }

    public function unchanged(): void
    {
        $this->counts['unchanged']++;
    }

    public function skipped(): void
    {
        $this->counts['skipped']++;
    }

    public function keptLocally(string $resource, string $external_id): void
    {
        $this->counts['kept_locally']++;
        $this->kept_locally[] = ['resource' => $resource, 'external_id' => $external_id];
    }

    /**
     * Records a failed record and prints it. The error that caused it, when given,
     * becomes the cause of the stop, so the run can tell where a systemic error came from.
     *
     * @throws ImportRunStoppedException when the run must stop
     */
    public function add(ImportFailure $failure, ?Throwable $cause = null): void
    {
        $this->failures[] = $failure;
        $this->counts['failed']++;
        $this->signature_counts[$failure->signature] = ($this->signature_counts[$failure->signature] ?? 0) + 1;

        $this->output?->writeln(sprintf(
            '<comment>%s %s [%s] %s error: %s</comment>',
            $failure->resource,
            $failure->externalId,
            $failure->stage->value,
            $failure->kind->value,
            $failure->message,
        ));

        $reason = match (true) {
            $failure->kind === ImportFailureKind::Systemic => "Stopped: systemic error, {$failure->resource} {$failure->externalId} [{$failure->stage->value}] {$failure->message}",
            $this->fail_fast => "Stopped: --fail-fast, {$failure->resource} {$failure->externalId} [{$failure->stage->value}] {$failure->message}",
            $this->signature_counts[$failure->signature] >= $this->max_same_error => "Stopped: {$this->signature_counts[$failure->signature]} failures with the same error, {$failure->resource} [{$failure->stage->value}] {$failure->message}",
            default => null,
        };

        if ($reason !== null) {
            $this->stop_reason = $reason;

            throw new ImportRunStoppedException($reason, previous: $cause);
        }
    }

    /**
     * @return list<ImportFailure>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    public function failureCount(): int
    {
        return count($this->failures);
    }

    /**
     * @return array<string, int>
     */
    public function countsBySignature(): array
    {
        return $this->signature_counts;
    }

    /**
     * @return array{created: int, updated: int, unchanged: int, kept_locally: int, skipped: int, failed: int}
     */
    public function counts(): array
    {
        return $this->counts;
    }

    /**
     * @return list<array{resource: string, external_id: string}>
     */
    public function keptLocallyRecords(): array
    {
        return $this->kept_locally;
    }

    public function stopReason(): ?string
    {
        return $this->stop_reason;
    }

    /**
     * Whether the importer reported anything: an importer that does not use the report leaves it empty.
     */
    public function hasEntries(): bool
    {
        return $this->counts !== self::EMPTY_COUNTS;
    }

    /**
     * @return array{stopped: string|null, counts: array{created: int, updated: int, unchanged: int, kept_locally: int, skipped: int, failed: int}, kept_locally: list<array{resource: string, external_id: string}>, failures: list<array{resource: string, external_id: string, stage: string, kind: string, exception: string, message: string, signature: string}>}
     */
    public function toArray(): array
    {
        return [
            'stopped' => $this->stop_reason,
            'counts' => $this->counts,
            'kept_locally' => $this->kept_locally,
            'failures' => array_map(static fn (ImportFailure $failure): array => $failure->toArray(), $this->failures),
        ];
    }

    public function writeJson(string $path): void
    {
        try {
            $json = json_encode($this->toArray(), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new RuntimeException("Cannot encode the import failure report: {$exception->getMessage()}", previous: $exception);
        }

        if (@file_put_contents($path, $json . PHP_EOL) === false) {
            throw new RuntimeException("Cannot write the import failure report to {$path}.");
        }
    }
}
