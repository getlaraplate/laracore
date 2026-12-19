<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\StoresDatesInApplicationTimezone;
use Override;

/**
 * A model over `dated_records` with one column per date cast, to read what each one stores.
 *
 * @property mixed $released_on
 * @property mixed $opened_on
 * @property mixed $happened_at
 */
final class DatedRecordStub extends Model
{
    use StoresDatesInApplicationTimezone;

    public $timestamps = false;

    protected $table = 'dated_records';

    protected $guarded = [];

    #[Override]
    protected function casts(): array
    {
        return [
            'released_on' => 'date',
            'opened_on' => 'immutable_date',
            'happened_at' => 'datetime',
        ];
    }
}
