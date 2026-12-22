<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Override;

/**
 * For a model whose table has a column named `sequence`.
 *
 * yajra/laravel-oci8 reads `$model->sequence` of a model the Eloquent builder inserts as the name of the sequence its
 * key comes from. On such a model that is the column's value, so on Oracle the insert asked for the next value of a
 * sequence named after it ("1".NEXTVAL, ORA-02289). The model inserts through the query builder instead, which the
 * driver leaves to the trigger it creates for the key, as on every other table. Nothing else changes:
 * `performInsert()` fires the model events and applies the timestamps and casts before and after this call, and the
 * Eloquent builder forwards `insertGetId()` to the same query builder.
 *
 * `SequenceColumnModelsTest` fails for a model with the column that does not use this trait.
 */
trait HasSequenceColumn
{
    /**
     * @param  Builder<static>  $query
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    protected function insertAndSetId(Builder $query, $attributes): void // @pest-ignore-type: Eloquent declares $attributes untyped, and an override cannot narrow it
    {
        $key_name = $this->getKeyName();

        $this->setAttribute($key_name, $query->toBase()->insertGetId($attributes, $key_name));
    }
}
