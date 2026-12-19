<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Laraplate\Core\Filament\Utils\ReportsBulkOutcome;

/**
 * A class that uses the bulk outcome helpers, so a test can call them as a table does.
 */
final class BulkOutcomeHost
{
    use ReportsBulkOutcome;
}
