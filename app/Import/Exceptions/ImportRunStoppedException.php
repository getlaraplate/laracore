<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Exceptions;

use RuntimeException;

/**
 * Thrown by the failure report when the run must stop: a systemic error, `--fail-fast`, or one error repeated
 * `--max-same-error` times. An importer that isolates its records must let it through, not report it as a
 * failure of the record it was importing.
 */
final class ImportRunStoppedException extends RuntimeException {}
