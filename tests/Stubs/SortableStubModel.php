<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\SortableTrait;
use Spatie\EloquentSortable\Sortable;

class SortableStubModel extends Model implements Sortable
{
    use SortableTrait;

    public $timestamps = false;

    protected $table = 'sortable_stub';

    protected $fillable = ['order'];

    protected $casts = [
        'order' => 'integer',
    ];

    /**
     * @var array<string, mixed>
     */
    protected array $sortable = [
        'order_column_name' => 'order',
        'sort_when_creating' => true,
    ];
}
