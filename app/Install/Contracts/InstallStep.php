<?php

declare(strict_types=1);

namespace Laraplate\Core\Install\Contracts;

use Laraplate\Core\Install\InstallReport;
use RuntimeException;

/**
 * One part of `laraplate:install`. The command runs its steps in order, after the preflight and the module choice:
 * `plan()`, then, unless it pretends, `apply()`.
 */
interface InstallStep
{
    /**
     * Read the application and record in the report what `apply()` would write (`planFile()`), what else it would
     * do (`describe()`) and what the user must do (`instruct()`; the command prints these after `apply()`).
     * It may ask the questions that shape the plan; it never writes.
     *
     * @throws RuntimeException when the installation cannot go on
     */
    public function plan(InstallReport $report): void;

    /**
     * Do what the last `plan()` recorded. A new file is written; a change to an existing file is shown and
     * written only after a yes, and when the run is not interactive it is shown with what to do instead.
     *
     * @throws RuntimeException when the step cannot complete
     */
    public function apply(): void;
}
