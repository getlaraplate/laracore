<?php

declare(strict_types=1);

namespace Modules\Core\Models\Concerns;

use Override;

/**
 * Stores a date in the application timezone, which is fixed to UTC, whatever zone it was built in.
 *
 * Eloquent formats an assigned date in the zone the instance carries, without converting it: an instant built in
 * another zone (a parse with a zone, a value from a picker) would be stored as its wall-clock time and read back as
 * UTC, off by the zone's offset. Converting to the application timezone first keeps the instant.
 *
 * @phpstan-require-extends \Illuminate\Database\Eloquent\Model
 */
trait StoresDatesInApplicationTimezone
{
    /**
     * Convert a date to a storable string in the application timezone.
     */
    #[Override]
    public function fromDateTime(mixed $value): mixed
    {
        if (empty($value)) {
            return $value;
        }

        return $this->asDateTime($value)
            ->setTimezone(config()->string('app.timezone'))
            ->format($this->getDateFormat());
    }
}
