<?php

declare(strict_types=1);

namespace Modules\Core\Import\Enums;

/**
 * What a failed record means for the run.
 *
 * `Record` — the record itself is bad: it is reported and the run goes on.
 * `Transient` — the source or the database may answer next time: retried, then treated as a record error.
 * `Systemic` — nothing after it can succeed, or the cause is unknown: the run stops.
 */
enum ImportFailureKind: string
{
    case Record = 'record';
    case Transient = 'transient';
    case Systemic = 'systemic';
}
