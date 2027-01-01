<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Support;

use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Laraplate\Core\Import\Enums\ImportFailureKind;
use Laraplate\Core\Import\Enums\ImportFailureStage;
use Laraplate\Core\Import\Exceptions\RowImportException;
use Laraplate\Core\Import\ValueObjects\ImportFailure;
use LogicException;
use PDOException;
use Throwable;

/**
 * Tells what an error raised while importing one record means for the run, and
 * describes it without the payload that caused it.
 *
 * A record error is reported and the run goes on; a transient error is retried by
 * the importer and then treated as a record error; a systemic error stops the run.
 * An error this class does not recognise is systemic: failing safe costs a re-run,
 * going on after a broken setup costs a whole run of failures.
 *
 * The signature groups failures that share a cause, so a run can stop after the
 * same error repeats. It never holds the SQL, a bound value or a URL.
 */
final class ImportFailureClassifier
{
    use DetectsConcurrencyErrors;
    use DetectsLostConnections;

    private const int MESSAGE_LENGTH = 300;

    /**
     * MySQL error codes of a deadlock and a lock wait timeout.
     */
    private const array LOCK_DRIVER_CODES = [1205, 1213];

    /**
     * A quoted value kept in a readable message: a name of up to 64 characters, such as a key or a column.
     */
    private const string QUOTED_NAME = '/^[A-Za-z_][\w.]{0,63}$/';

    /**
     * The start of an absolute path: a slash that follows no word, a drive letter or a network folder.
     */
    private const string PATH = '#(?<!\w)/[^\s/]|\b[A-Za-z]:\\\\|\\\\\\\\\w#u';

    private const string UNEXPECTED = 'Unexpected error: the details are in the log of the application.';

    public function failure(string $resource, string $external_id, ImportFailureStage $stage, Throwable $exception): ImportFailure
    {
        return new ImportFailure(
            resource: $resource,
            externalId: $external_id,
            stage: $stage,
            kind: $this->kind($exception, $stage),
            exceptionClass: $exception::class,
            message: $this->message($exception),
            signature: $this->signature($exception, $stage, $resource),
        );
    }

    public function kind(Throwable $exception, ImportFailureStage $stage): ImportFailureKind
    {
        // A value a mapper cannot read, such as a date or a timezone, is the payload's
        // fault; any other logic error is a bug in the setup.
        if ($exception instanceof InvalidArgumentException && $stage === ImportFailureStage::Map) {
            return ImportFailureKind::Record;
        }

        if ($exception instanceof LogicException) {
            return ImportFailureKind::Systemic;
        }

        if ($exception instanceof RowImportException || $exception instanceof ModelNotFoundException) {
            return ImportFailureKind::Record;
        }

        if ($exception instanceof QueryException) {
            return $this->queryKind($exception);
        }

        if ($exception instanceof ConnectionException) {
            return ImportFailureKind::Transient;
        }

        if ($exception instanceof RequestException) {
            return $this->httpKind($exception->response->status());
        }

        // Mapping reads one payload: whatever goes wrong there is that payload's fault.
        return $stage === ImportFailureStage::Map ? ImportFailureKind::Record : ImportFailureKind::Systemic;
    }

    public function signature(Throwable $exception, ImportFailureStage $stage, string $resource): string
    {
        $prefix = $stage->value . '|' . $exception::class;

        if ($exception instanceof QueryException) {
            return implode('|', [
                $prefix,
                $this->sqlState($exception),
                (string) ($exception->errorInfo[1] ?? ''),
                $this->constraintName($exception) ?? '',
            ]);
        }

        if ($exception instanceof RequestException) {
            return "{$prefix}|http {$exception->response->status()}|{$resource}";
        }

        return $prefix . '|' . $this->normalize($this->firstLine($exception->getMessage()));
    }

    /**
     * A readable first line for the operator: no SQL, no bound value, no URL.
     */
    public function message(Throwable $exception): string
    {
        if ($exception instanceof RequestException) {
            return 'HTTP ' . $exception->response->status();
        }

        if ($exception instanceof QueryException) {
            $previous = $exception->getPrevious();
            $driver_message = $previous instanceof Throwable ? $previous->getMessage() : (string) ($exception->errorInfo[2] ?? '');
            $constraint = $this->constraintName($exception);
            $line = $this->dropQuotedValues($this->firstLine($driver_message));

            return $this->cut($constraint === null ? $line : "{$line} [{$constraint}]");
        }

        return $this->cut($this->dropUrls($this->dropQuotedPayload($this->firstLine($exception->getMessage()))));
    }

    /**
     * The message for the report and the notification of an interactive import, which a person without access to the
     * server reads. Where a path ends cannot be told, since a folder may hold a space: a message that seems to name
     * one is replaced as a whole and goes to the log.
     */
    public function messageForReport(Throwable $exception): string
    {
        $message = $this->message($exception);

        if (preg_match(self::PATH, $message) === 0) {
            return $message;
        }

        Log::warning('An error of an interactive import was left out of its report because it names a path.', [
            'exception' => $exception::class,
            'error' => $message,
        ]);

        return self::UNEXPECTED;
    }

    private function queryKind(QueryException $exception): ImportFailureKind
    {
        if ($this->causedByLostConnection($exception)) {
            return ImportFailureKind::Systemic;
        }

        $driver_code = $exception->errorInfo[1] ?? null;

        if ($this->causedByConcurrencyError($exception)
            || in_array($this->sqlState($exception), ['40001', '40P01'], true)
            || (is_int($driver_code) && in_array($driver_code, self::LOCK_DRIVER_CODES, true))) {
            return ImportFailureKind::Transient;
        }

        if ($exception instanceof UniqueConstraintViolationException || str_starts_with($this->sqlState($exception), '23')) {
            return ImportFailureKind::Record;
        }

        return ImportFailureKind::Systemic;
    }

    private function httpKind(int $status): ImportFailureKind
    {
        return match (true) {
            $status === 401, $status === 403 => ImportFailureKind::Systemic,
            $status === 429, $status >= 500 => ImportFailureKind::Transient,
            $status >= 400 => ImportFailureKind::Record,
            default => ImportFailureKind::Systemic,
        };
    }

    private function sqlState(QueryException $exception): string
    {
        $state = $exception->errorInfo[0] ?? null;

        if (is_string($state) && $state !== '') {
            return $state;
        }

        $previous = $exception->getPrevious();

        return $previous instanceof PDOException ? (string) $previous->getCode() : '';
    }

    /**
     * The constraint a violation names, as MySQL, SQLite and PostgreSQL print it.
     */
    private function constraintName(QueryException $exception): ?string
    {
        $previous = $exception->getPrevious();
        $driver_message = (string) ($exception->errorInfo[2] ?? ($previous instanceof Throwable ? $previous->getMessage() : ''));

        foreach ([
            "/for key '([^']+)'/",
            '/constraint failed: ([\w.]+(?:, [\w.]+)*)/',
            '/constraint "([^"]+)"/',
        ] as $pattern) {
            if (preg_match($pattern, $driver_message, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    private function normalize(string $line): string
    {
        $line = $this->dropUrls($this->dropQuotedValues($line, ''));
        $line = (string) preg_replace('/\d+/', '#', $line);

        return mb_trim((string) preg_replace('/\s+/', ' ', $line));
    }

    private function dropQuotedValues(string $line, string $replacement = '?'): string
    {
        return (string) preg_replace(['/\'[^\']*\'/', '/"[^"]*"/', '/`[^`]*`/'], $replacement, $line);
    }

    /**
     * Drops quoted values that read as payload, such as a date or a sentence, and keeps a quoted
     * name, such as an array key or a column, which tells the operator what was missing.
     */
    private function dropQuotedPayload(string $line): string
    {
        return (string) preg_replace_callback(
            ['/\'([^\']*)\'/', '/"([^"]*)"/', '/`([^`]*)`/'],
            static fn (array $match): string => preg_match(self::QUOTED_NAME, $match[1]) === 1 ? $match[0] : '?',
            $line,
        );
    }

    private function dropUrls(string $line): string
    {
        return (string) preg_replace('#\bhttps?://\S+#i', '<url>', $line);
    }

    private function firstLine(string $message): string
    {
        return mb_trim(strtok($message, "\n") ?: '');
    }

    private function cut(string $line): string
    {
        return mb_strlen($line) > self::MESSAGE_LENGTH ? mb_substr($line, 0, self::MESSAGE_LENGTH) . '...' : $line;
    }
}
