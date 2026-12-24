<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISearchableModel;
use Laraplate\Core\Search\Traits\Searchable;

/**
 * Searchable model whose indexing is recorded instead of sent to an engine, to
 * assert which key ranges a fanned-out reindex reaches.
 */
class ReindexFanOutStubModel extends Model implements ISearchableModel
{
    use Searchable;

    /**
     * @var list<int|string>
     */
    public static array $indexed = [];

    public $timestamps = false;

    protected $table = 'core_test_reindex_fan_out_stub';

    protected $guarded = [];

    public function queueMakeSearchable($models): void
    {
        foreach ($models as $model) {
            self::$indexed[] = $model->getKey();
        }
    }
}
