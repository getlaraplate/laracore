<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Crud\DTOs;

/**
 * What became of one record of a bulk operation.
 */
enum BulkOutcomeStatus: string
{
    /**
     * The write was done.
     */
    case Applied = 'applied';

    /**
     * The write was kept for approval instead of being done (the single write answers `202`).
     */
    case Captured = 'captured';

    /**
     * The write was turned down, with the reason in the outcome.
     */
    case Refused = 'refused';

    /**
     * No record with that key that the caller may read.
     */
    case NotFound = 'not_found';
}
