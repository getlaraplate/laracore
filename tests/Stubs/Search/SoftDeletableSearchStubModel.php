<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISearchableModel;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Search\Traits\Searchable;
use Laraplate\Core\SoftDeletes\SoftDeletes;

/**
 * Searchable, soft-deletable model whose engine is injected, for asserting the
 * type of the `is_deleted` field in the base Searchable::toSearchableArray()
 * payload without a real search server.
 */
class SoftDeletableSearchStubModel extends Model implements ISearchableModel
{
    use Searchable;
    use SoftDeletes;

    public $timestamps = false;

    protected $table = 'core_test_soft_deletable_search_stub';

    protected $guarded = [];

    private ISearchEngine $engine;

    public function searchableUsing(): ISearchEngine
    {
        return $this->engine;
    }

    public function withEngine(ISearchEngine $engine): static
    {
        $this->engine = $engine;

        return $this;
    }
}
