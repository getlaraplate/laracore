<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Services;

use Laraplate\Core\Search\Contracts\ISearchMaintenanceGuard;

/**
 * Default binding: nothing in Core competes with index maintenance, so it is never blocked.
 */
final readonly class NullSearchMaintenanceGuard implements ISearchMaintenanceGuard
{
    public function blockedReason(): ?string
    {
        return null;
    }
}
