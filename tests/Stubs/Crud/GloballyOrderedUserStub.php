<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Crud;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * A model on the users table whose default order comes from a global scope, as the `global_ordered` scope of contents
 * and taxonomies does: a list that names no sort must keep that order, with the primary key only breaking its ties.
 */
final class GloballyOrderedUserStub extends Model
{
    protected $table = 'users';

    protected $guarded = [];

    #[Override]
    protected static function booted(): void
    {
        self::addGlobalScope('global_ordered', static function (Builder $query): void {
            $query->orderBy($query->getModel()->qualifyColumn('username'), 'desc');
        });
    }
}
