<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\ISearchableModel;
use Laraplate\Core\Search\Contracts\ISearchEngine;
use Laraplate\Core\Search\Traits\Searchable;

/**
 * A searchable model that cannot be soft-deleted: Core's Searchable without SoftDeletes, on a plain Eloquent model.
 */
class PlainSearchStubModel extends Model implements ISearchableModel
{
    use Searchable;

    public $timestamps = false;

    protected $table = 'core_test_plain_search_stub';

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
