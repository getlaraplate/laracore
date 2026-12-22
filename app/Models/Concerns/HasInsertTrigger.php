<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Override;

/**
 * For a model whose table has an insert trigger that writes a row of a table with an identity column.
 *
 * On SQL Server pdo_sqlsrv reads the new key with `SELECT @@IDENTITY`, the last identity value of the session, so the
 * model got the key of the row the trigger wrote. `SCOPE_IDENTITY()` stays in the scope of the insert, but a later
 * statement is another scope, so the model reads it in the same batch as the insert. An `OUTPUT` clause is refused on
 * a table with an enabled trigger. The other drivers keep the insert Eloquent runs.
 *
 * `PresetInsertKeyTest` (engines group) fails on SQL Server without this trait.
 */
trait HasInsertTrigger
{
    /**
     * @param  Builder<static>  $query
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    protected function insertAndSetId(Builder $query, $attributes): void // @pest-ignore-type: Eloquent declares $attributes untyped, and an override cannot narrow it
    {
        $connection = $this->getConnection();

        if ($connection->getDriverName() !== 'sqlsrv') {
            parent::insertAndSetId($query, $attributes);

            return;
        }

        $base = $query->toBase();

        /** @var object{id: int|numeric-string} $row */
        $row = $connection->selectOne(
            'SET NOCOUNT ON; ' . $base->getGrammar()->compileInsert($base, $attributes) . '; SELECT CAST(SCOPE_IDENTITY() AS BIGINT) AS id',
            $base->cleanBindings(Arr::flatten($attributes, 1)),
            false,
        );

        $this->setAttribute($this->getKeyName(), (int) $row->id);
    }
}
