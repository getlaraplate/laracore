<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Database;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A row of every date column a migration declares, written and read with the default date format of the connection.
 *
 * @property Carbon|null $at_ms
 * @property Carbon|null $at
 * @property Carbon|null $day
 * @property Carbon|null $created_at
 * @property Carbon|null $deleted_at
 */
class MomentStubModel extends Model
{
    use SoftDeletes;

    public const string TABLE = 'core_test_moments';

    protected $table = self::TABLE;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'at_ms' => 'datetime',
            'at' => 'datetime',
            'day' => 'date',
        ];
    }
}
