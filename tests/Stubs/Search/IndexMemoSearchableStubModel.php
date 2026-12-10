<?php

declare(strict_types=1);

namespace Modules\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\ISearchableModel;
use Modules\Core\Search\Traits\Searchable;

/**
 * Searchable model backed by an {@see IndexCheckCountingEngineStub}.
 */
class IndexMemoSearchableStubModel extends Model implements ISearchableModel
{
    use Searchable;

    public IndexCheckCountingEngineStub $engine;

    protected $table = 'core_settings';

    protected $guarded = [];

    public function searchableAs(): string
    {
        return 'core_index_memo_stub';
    }

    public function searchableUsing(): IndexCheckCountingEngineStub
    {
        return $this->engine;
    }

    public function withEngine(IndexCheckCountingEngineStub $engine): static
    {
        $this->engine = $engine;

        return $this;
    }
}
