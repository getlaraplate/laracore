<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use LogicException;
use Override;
use Throwable;

/**
 * For a model whose table has an insert trigger that writes a row of a table with an identity column.
 *
 * On SQL Server pdo_sqlsrv reads the new key with `SELECT @@IDENTITY`, the last identity value of the session, so the
 * model got the key of the row the trigger wrote. `SCOPE_IDENTITY()` stays in the scope of the insert, but a later
 * statement is another scope, so the model reads it in the same batch as the insert. An `OUTPUT` clause is refused on
 * a table with an enabled trigger. The other drivers keep the insert Eloquent runs.
 *
 * `PresetInsertKeyTest` (engines group) fails on SQL Server without this trait. Under `pretend()` the insert sets no
 * key, and a NULL `SCOPE_IDENTITY()` throws instead of giving the model key 0.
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
        // The hooks Builder::insertGetId() runs, which a raw select skips.
        $base->applyBeforeQueryCallbacks();

        // NOCOUNT goes off again in the batch: with emulated prepares or SQLSRV_ATTR_DIRECT_QUERY the batch is not a
        // prepared statement, and the setting would outlive it for the session. An error that aborts the batch skips
        // that last statement, so it runs on its own then: a pooled session with NOCOUNT on reads -1 affected rows.
        try {
            $row = $connection->selectOne(
                'SET NOCOUNT ON; ' . $base->getGrammar()->compileInsert($base, $attributes) . '; SELECT CAST(SCOPE_IDENTITY() AS BIGINT) AS id; SET NOCOUNT OFF',
                $base->cleanBindings(Arr::flatten($attributes, 1)),
                false,
            );
        } catch (Throwable $exception) {
            try {
                $connection->statement('SET NOCOUNT OFF');
            } catch (Throwable) {
                // The insert's own error is the one to report: a lost connection takes its session with it.
            }

            throw $exception;
        }

        // A pretended query runs nothing and returns no row, as Eloquent's own insert leaves no key.
        if ($row === null && $connection->pretending()) {
            return;
        }

        $id = is_object($row) ? ($row->id ?? null) : null;

        // NULL when no identity was written in the scope of the insert: an INSTEAD OF trigger, or a table without one.
        if (! is_int($id) && ! (is_string($id) && is_numeric($id))) {
            throw new LogicException(sprintf('SQL Server gave no identity for the insert into %s: SCOPE_IDENTITY() is NULL, as on a table with an INSTEAD OF insert trigger or without an identity column.', $this->getTable()));
        }

        $connection->recordsHaveBeenModified();

        $this->setAttribute($this->getKeyName(), (int) $id);
    }
}
