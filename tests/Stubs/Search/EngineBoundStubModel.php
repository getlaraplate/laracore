<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;

/**
 * Model whose `searchableUsing()` returns whatever engine double the test hands it, so
 * {@see \Laraplate\Core\Search\Services\AdvancedSearchService} can be driven without Scout.
 */
final class EngineBoundStubModel extends Model
{
    public function __construct(private readonly mixed $engine = null)
    {
        parent::__construct();
    }

    public function searchableUsing(): mixed
    {
        return $this->engine;
    }
}
