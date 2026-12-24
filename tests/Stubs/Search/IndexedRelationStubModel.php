<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Search;

use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A related record for {@see \Laraplate\Core\Search\Schema\IndexedRelation}: its attributes are set in memory, no
 * table is read.
 */
final class IndexedRelationStubModel extends Model
{
    #[Override]
    protected $guarded = [];
}
