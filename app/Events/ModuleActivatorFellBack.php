<?php

declare(strict_types=1);

namespace Laraplate\Core\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Event emitted when the multi module activator could not check the `modules` table, on a database or cache error,
 * and reads the module statuses from the statuses file of the file activator instead. The boot goes on with the
 * file's statuses. It is emitted once per process, after the application has booted, so a listener registered while
 * it boots receives it. The message has the credentials of the database and Redis configuration masked.
 */
final readonly class ModuleActivatorFellBack
{
    use Dispatchable;

    /**
     * @param  class-string  $exceptionClass  The class of the error the check hit.
     * @param  string  $message  The error message, credentials masked.
     */
    public function __construct(
        public string $exceptionClass,
        public string $message,
    ) {}
}
