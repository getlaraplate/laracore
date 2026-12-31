<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISoftDeletableModel;
use Laraplate\Core\Models\Concerns\SortableTrait;
use Laraplate\Core\SoftDeletes\SoftDeletes;
use Spatie\EloquentSortable\Sortable;

/**
 * A record kept in an order by hand, for the tables of the backoffice.
 */
final class OrderedListing extends Model implements ISoftDeletableModel, Sortable
{
    use SoftDeletes;
    use SortableTrait;

    public const string TABLE = 'core_test_ordered_listings';

    protected $table = self::TABLE;

    protected $guarded = [];
}
