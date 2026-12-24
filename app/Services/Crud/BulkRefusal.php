<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Crud;

use BadMethodCallException;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\RecordsNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laraplate\Core\Approvals\PendingDeletionLock;
use Laraplate\Core\Exceptions\CrudWriteNotAllowedException;
use Laraplate\Core\Locking\Exceptions\CannotUnlockException;
use Laraplate\Core\Locking\Exceptions\LockedModelException;
use Laraplate\Core\Locking\Exceptions\MissingLockVersionException;
use Laraplate\Core\Locking\Exceptions\StaleModelLockingException;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcome;
use Laraplate\Core\Services\Crud\DTOs\BulkOutcomeStatus;
use Laraplate\Core\Versioning\Exceptions\MembershipConflictException;
use Laraplate\Core\Versioning\Exceptions\RevisionConflictException;
use Throwable;
use UnexpectedValueException;

/**
 * Turns the exceptions a single-record write answers with an HTTP status into the outcome of that record in a bulk
 * operation: the ones `CrudController` maps to `4xx` are a refusal (or a missing record) with their reason, anything
 * else is not a refusal and the caller decides what it is.
 */
final class BulkRefusal
{
    /**
     * @return BulkOutcome|null null when the exception is not one a client acts on (a fault of the server)
     */
    public static function outcomeFor(int|string|null $id, Throwable $exception, ?int $index = null): ?BulkOutcome
    {
        if ($exception instanceof ModelNotFoundException || $exception instanceof RecordsNotFoundException) {
            return new BulkOutcome($id, BulkOutcomeStatus::NotFound, index: $index);
        }

        $reason = self::reasonFor($exception);

        return $reason === null ? null : new BulkOutcome($id, BulkOutcomeStatus::Refused, $reason, $index);
    }

    private static function reasonFor(Throwable $exception): ?string
    {
        if ($exception instanceof UniqueConstraintViolationException) {
            return 'A record with the same unique value already exists.';
        }

        if ($exception instanceof ValidationException) {
            return $exception->getMessage();
        }

        $refusals = [
            PendingDeletionLock::class,
            LockedModelException::class,
            CannotUnlockException::class,
            StaleModelLockingException::class,
            MissingLockVersionException::class,
            RevisionConflictException::class,
            MembershipConflictException::class,
            CrudWriteNotAllowedException::class,
            AuthorizationException::class,
            DomainException::class,
            UnexpectedValueException::class,
            BadMethodCallException::class,
            InvalidArgumentException::class,
        ];

        foreach ($refusals as $refusal) {
            if ($exception instanceof $refusal) {
                return $exception->getMessage();
            }
        }

        return null;
    }
}
