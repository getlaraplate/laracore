<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Stubs\Filament;

use Modules\Core\Filament\Utils\ReportsBulkOutcome;

/**
 * A class that uses the bulk outcome helpers, so a test can call them as a table does.
 */
final class BulkOutcomeHost
{
    use ReportsBulkOutcome;
}
