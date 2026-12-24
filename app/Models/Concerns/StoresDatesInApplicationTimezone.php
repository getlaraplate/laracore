<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Concerns;

use Override;

/**
 * Stores a date in the application timezone, which is fixed to UTC, whatever zone it was built in, and a date cast
 * as the calendar date alone.
 *
 * Eloquent formats an assigned date in the zone the instance carries, without converting it: an instant built in
 * another zone (a parse with a zone, a value from a picker) would be stored as its wall-clock time and read back as
 * UTC, off by the zone's offset. Converting to the application timezone first keeps the instant.
 *
 * A `date` or `immutable_date` cast is a calendar date, not an instant: Eloquent would still store it with the time of
 * the connection's date format, which a DATE column on Db2 for LUW refuses (CLI0114E). It is stored as `Y-m-d`, taken
 * in the zone the value carries, so the date a user picked does not move by the zone's offset.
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

    /**
     * Set an attribute, storing a date cast as the calendar date alone.
     *
     * @param  string  $key
     * @return $this
     */
    #[Override]
    public function setAttribute($key, $value)
    {
        if ($value !== null && $value !== '' && $this->isDateOnlyCastAttribute($key)) {
            $this->attributes[$key] = $this->asDateTime($value)->format('Y-m-d');

            return $this;
        }

        return parent::setAttribute($key, $value);
    }

    /**
     * Whether the attribute has a `date` or `immutable_date` cast and no set mutator of its own.
     */
    private function isDateOnlyCastAttribute(string $key): bool
    {
        return $this->hasCast($key, ['date', 'immutable_date'])
            && ! $this->hasSetMutator($key)
            && ! $this->hasAttributeSetMutator($key);
    }
}
