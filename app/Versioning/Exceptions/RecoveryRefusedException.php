<?php

declare(strict_types=1);

namespace Laraplate\Core\Versioning\Exceptions;

use RuntimeException;

/**
 * A recovery that may not run, refused before any write, with the reason the backoffice and the console show.
 */
final class RecoveryRefusedException extends RuntimeException
{
    public const string NO_SNAPSHOT = 'no-snapshot';

    public const string KEY_TAKEN = 'key-taken';

    public const string MISSING_REQUIRED_VALUE = 'missing-required-value';

    public const string NOT_VERSIONED = 'not-versioned';

    private const array MESSAGES = [
        self::NO_SNAPSHOT => 'The record has no snapshot left: it can no longer be recovered.',
        self::KEY_TAKEN => 'Another record now uses the key of the deleted one.',
        self::MISSING_REQUIRED_VALUE => 'The snapshot lacks a value the table requires: %s.',
        self::NOT_VERSIONED => 'The model keeps no history, so it has no snapshot to recover from.',
    ];

    /**
     * @param  list<string>  $columns  the required columns the snapshot lacks
     */
    public function __construct(public readonly string $reason, public readonly array $columns = [])
    {
        parent::__construct(sprintf(self::MESSAGES[$reason] ?? $reason, implode(', ', $columns)));
    }
}
