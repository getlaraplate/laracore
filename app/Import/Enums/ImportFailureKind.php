<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Enums;

/**
 * What a failed record means for the run.
 *
 * `Record`. The record itself is bad: it is reported and the run goes on.
 * `Transient`. The source or the database may answer next time: retried, then treated as a record error.
 * `Systemic`. Nothing after it can succeed, or the cause is unknown: the run stops.
 */
enum ImportFailureKind: string
{
    case Record = 'record';
    case Transient = 'transient';
    case Systemic = 'systemic';
}
